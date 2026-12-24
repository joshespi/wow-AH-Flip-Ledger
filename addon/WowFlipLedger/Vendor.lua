-- Under-vendor warning: an auction whose unit price, after the auction house's 5% cut, pays less
-- than the vendor would. A big red banner over Blizzard's auction window while the price is too low,
-- and a raid-warning style message, sound and chat line after any such post (TSM's included).
-- Hooks only read: nothing here can stop or change a post. Frame and method names are unverified
-- in game (PLAN.md).
local ADDON, ns = ...

local REPEAT_SECONDS = 30
local REFRESH_SECONDS = 0.25

-- The vendor price and what the auction nets per unit, when the vendor pays more; else nil.
-- A unit price of 0 (none entered yet) never warns.
function ns.underVendor(id, unit)
    unit = tonumber(unit)
    local vendor = tonumber(id) and ns.vendorUnit(tonumber(id))
    if not (vendor and unit and unit > 0) then
        return nil
    end
    local net = unit * (1 - ns.AH_CUT)
    if net < vendor then
        return vendor, net
    end
end

-- "5%": the auction house cut as shown in the warnings.
local function cutText()
    return string.format("%d%%", ns.whole(ns.AH_CUT * 100))
end

-- The sell banner's detail text, or nil.
function ns.vendorWarning(id, unit)
    local vendor, net = ns.underVendor(id, unit)
    if vendor then
        return string.format("You get %s each after the %s cut. A vendor pays %s.", ns.money(net), cutText(), ns.money(vendor))
    end
end

-- After a post -------------------------------------------------------------------------------

-- Large text mid-screen with the raid warning sound; the small error text where that is missing.
local function shout(text)
    local red = ns.color("red")
    if RaidNotice_AddMessage and RaidWarningFrame then
        RaidNotice_AddMessage(RaidWarningFrame, text, { r = red[1], g = red[2], b = red[3] })
    elseif UIErrorsFrame and UIErrorsFrame.AddMessage then
        UIErrorsFrame:AddMessage(text, red[1], red[2], red[3])
    end
    if PlaySound and SOUNDKIT and SOUNDKIT.RAID_WARNING then
        PlaySound(SOUNDKIT.RAID_WARNING, "Master")
    end
end

-- Item id => time last warned: TSM posts one auction per call, so a batch warns once.
local warned = {}

function ns.warnPosted(id, unit, qty)
    local vendor, net = ns.underVendor(id, unit)
    if not vendor then
        return
    end
    id = tonumber(id)
    local now = time()
    if warned[id] and now - warned[id] < REPEAT_SECONDS then
        return
    end
    warned[id] = now

    local count = (tonumber(qty) or 0) > 1 and (ns.whole(qty) .. " x ") or ""
    local msg = string.format("Posted %s%s at %s each, below vendor: you get %s after the %s cut, a vendor pays %s.",
        count, ns.itemName(id), ns.money(unit), ns.money(net), cutText(), ns.money(vendor))
    ns.print(ns.colorCode("red") .. msg .. "|r")
    shout("WFL: " .. ns.itemName(id) .. " posted BELOW VENDOR price")
end

local function locationId(location)
    if not (C_Item and C_Item.GetItemID and location) then
        return nil
    end
    local ok, id = pcall(C_Item.GetItemID, location)
    return ok and tonumber(id) or nil
end

-- Retail commodities: unitPrice is per unit.
function ns.onPostCommodityPrice(location, _, quantity, unitPrice)
    ns.warnPosted(locationId(location), unitPrice, quantity)
end

-- Retail items: one auction of quantity units; buyout (else the bid) per unit.
function ns.onPostItemPrice(location, _, quantity, bid, buyout)
    local unit = (tonumber(buyout) or 0) > 0 and buyout or bid
    ns.warnPosted(locationId(location), unit, quantity)
end

-- Legacy AH (Forever, Classic): prices are per stack; the item sits in the sell slot.
local legacyId -- last item seen in the sell slot, in case the post has already emptied it

-- The sell slot's item id and stack count (one API call).
local function sellItem()
    local _, _, count, _, _, _, _, _, _, id = GetAuctionSellItemInfo()
    return tonumber(id), tonumber(count)
end

local function sellSlotId()
    if not GetAuctionSellItemInfo then
        return nil
    end
    return (sellItem()) or legacyId
end

function ns.onPostAuction(minBid, buyout, _, stackSize, numStacks)
    stackSize = tonumber(stackSize) or 1
    if stackSize < 1 then
        return
    end
    local stack = (tonumber(buyout) or 0) > 0 and buyout or minBid
    local unit = (tonumber(stack) or 0) / stackSize
    ns.warnPosted(sellSlotId(), unit, stackSize * (tonumber(numStacks) or 1))
end

-- Before a post: the sell frame ---------------------------------------------------------------

-- Retail sell frames (commodity and item) share GetItem() and GetUnitPrice().
local function retailPrice(f)
    local okI, location = pcall(f.GetItem, f)
    local okP, unit = pcall(f.GetUnitPrice, f)
    if okI and okP then
        return locationId(location), unit
    end
end

-- Legacy: BuyoutPrice (else StartPrice) per unit or per stack, as AuctionFrameAuctions.priceType
-- says (1 unit, 2 stack); without it, per stack.
local function legacyPrice()
    if not (GetAuctionSellItemInfo and MoneyInputFrame_GetCopper) then
        return nil
    end
    local id, count = sellItem()
    legacyId = id
    if not id then
        return nil
    end
    local okB, buyout = pcall(MoneyInputFrame_GetCopper, BuyoutPrice)
    local okS, start = pcall(MoneyInputFrame_GetCopper, StartPrice)
    local price = (okB and tonumber(buyout) or 0) > 0 and buyout or (okS and start)
    if not tonumber(price) then
        return id, nil
    end
    local auctions = AuctionFrameAuctions
    if auctions and auctions.priceType == 1 then
        return id, price
    end
    local stack = AuctionsStackSizeEntry and AuctionsStackSizeEntry.GetNumber and tonumber(AuctionsStackSizeEntry:GetNumber())
    if not stack or stack < 1 then
        stack = count or 1
    end
    return id, price / math.max(stack, 1)
end

-- The banner: pulsing red border, dark red fill, huge title, prices below. Sits on top of the
-- auction window, clamped to the screen, and takes no mouse input.
local function makeBanner(owner, window)
    local b = CreateFrame("Frame", nil, owner)
    b:SetSize(640, 76)
    b:SetPoint("BOTTOM", window, "TOP", 0, 6)
    b:SetFrameStrata("DIALOG")
    b:SetClampedToScreen(true)
    b.border = b:CreateTexture(nil, "BACKGROUND")
    b.border:SetAllPoints()
    b.border:SetColorTexture(1, 0.1, 0.1, 1)
    local fill = b:CreateTexture(nil, "BORDER")
    fill:SetPoint("TOPLEFT", 4, -4)
    fill:SetPoint("BOTTOMRIGHT", -4, 4)
    fill:SetColorTexture(0.35, 0, 0, 1)
    b.title = b:CreateFontString(nil, "OVERLAY", "GameFontNormalHuge")
    b.title:SetPoint("TOP", 0, -12)
    ns.setColor(b.title, "gold")
    b.title:SetText("BELOW VENDOR PRICE")
    b.detail = b:CreateFontString(nil, "OVERLAY", "GameFontHighlightLarge")
    b.detail:SetPoint("BOTTOM", 0, 13)
    b:SetScript("OnUpdate", function()
        b.border:SetAlpha(0.65 + 0.35 * math.sin(GetTime() * 5))
    end)
    b:Hide()
    return b
end

-- Shows the banner over window while parent (a sell frame) is shown and its price is too low.
-- read returns id, unit.
local watchers = {}

local function watch(parent, window, read)
    if not parent or watchers[parent] then
        return
    end
    local w = CreateFrame("Frame", nil, parent)
    local banner = makeBanner(w, window or parent)
    watchers[parent] = { frame = w, banner = banner }

    local elapsed = REFRESH_SECONDS
    -- Memo: skip rebuilding the text while item, price and vendor price are unchanged (the vendor
    -- price can arrive after the item does).
    local lastId, lastUnit, lastVendor, shown
    local function clear()
        lastId, lastUnit, lastVendor, shown = nil, nil, nil, nil
        banner:Hide()
    end
    -- A closed sell frame no longer names the slot's item for a later post (TSM's).
    w:SetScript("OnHide", function()
        clear()
        legacyId = nil
    end)
    w:SetScript("OnUpdate", function(_, dt)
        elapsed = elapsed + (dt or 0)
        if elapsed < REFRESH_SECONDS then
            return
        end
        elapsed = 0
        local ok, id, unit = pcall(read, parent)
        if not ok then
            clear()
            return
        end
        local vendor = tonumber(id) and ns.vendorUnit(tonumber(id))
        if shown ~= nil and id == lastId and unit == lastUnit and vendor == lastVendor then
            return
        end
        lastId, lastUnit, lastVendor = id, unit, vendor
        local text = ns.vendorWarning(id, unit)
        shown = text or false
        if text then
            banner.detail:SetText(text)
            banner:Show()
        else
            banner:Hide()
        end
    end)
end

function ns.watchSellFrames()
    local ah = AuctionHouseFrame
    if ah then
        for _, f in ipairs({ ah.CommoditiesSellFrame, ah.ItemSellFrame }) do
            if f and f.GetItem and f.GetUnitPrice then
                watch(f, ah, retailPrice)
            end
        end
    end
    if AuctionFrameAuctions and GetAuctionSellItemInfo then
        watch(AuctionFrameAuctions, AuctionFrame, legacyPrice)
    end
end

-- The watcher for a frame, for tests.
function ns.sellWatcher(parent)
    return watchers[parent]
end

ns.on("AUCTION_HOUSE_SHOW", ns.watchSellFrames)

if C_AuctionHouse then
    for name, fn in pairs({ PostCommodity = ns.onPostCommodityPrice, PostItem = ns.onPostItemPrice }) do
        if type(C_AuctionHouse[name]) == "function" then
            hooksecurefunc(C_AuctionHouse, name, fn)
        end
    end
end
if type(PostAuction) == "function" then
    hooksecurefunc("PostAuction", ns.onPostAuction)
end
