-- Drives Vendor.lua (the under-vendor warning) under Lua 5.1 with stubbed WoW APIs: the post hooks
-- on Retail and the legacy AH, and the sell frame banner. Run with addon/tests/run.sh.
local ADDON_DIR = assert(arg[1], "usage: lua vendor.lua <addon dir>")

local T = dofile((arg[0]:match("^(.*)[/\]") or ".") .. "/harness.lua")
local check, eq = T.check, T.eq

T.stubClock()
function GetBuildInfo() return "12.1.5", "70783", "Nov 1 2026", 120105 end
function GetTime() return 1 end
T.stubCoins()

local function mock()
    local o = { _scripts = {} }
    function o:RegisterEvent(e) self.registered = self.registered or {}; self.registered[e] = true end
    function o:SetScript(name, f) self._scripts[name] = f end
    for _, m in ipairs({ "SetSize", "SetPoint", "SetFrameStrata", "SetClampedToScreen" }) do o[m] = function() end end
    function o:Show() self._shown = true end
    function o:Hide() self._shown = false end
    function o:CreateTexture()
        return { SetAllPoints = function() end, SetPoint = function() end, SetColorTexture = function() end,
            SetAlpha = function(t, a) t._alpha = a end }
    end
    function o:CreateFontString()
        local fs = {}
        function fs:SetPoint() end
        function fs:SetTextColor() end
        function fs:SetText(s) self._text = s end
        return fs
    end
    return o
end
local frame, fire = T.stubFrames(mock)
T.stubHooks()

local printed = {}
function print(...) printed[#printed + 1] = table.concat({ ... }, " ") end
local onScreen = {}
RaidWarningFrame = {}
function RaidNotice_AddMessage(_, s) onScreen[#onScreen + 1] = s end
local sounds = 0
SOUNDKIT = { RAID_WARNING = 8959 }
function PlaySound() sounds = sounds + 1 end

-- Silk Cloth vendors for 1s 50c; Wyrmfish has no vendor price.
local SILK, FISH = 4306, 238371
local VENDOR = { [SILK] = 150, [FISH] = 0 }
local NAMES = { [SILK] = "Silk Cloth", [FISH] = "Wyrmfish" }
function GetItemInfo(id)
    return NAMES[id], nil, nil, nil, nil, nil, nil, nil, nil, nil, VENDOR[id]
end
C_Item = { GetItemID = function(loc) return loc.id end }

C_AuctionHouse = {
    PostCommodity = function() end,
    PostItem = function() end,
}
local sellSlot = {}
function GetAuctionSellItemInfo() return unpack(sellSlot, 1, 10) end
function PostAuction() end

local ns = T.load(ADDON_DIR, { "Core.lua", "Vendor.lua" })

-- The threshold ----------------------------------------------------------------------------------

eq(ns.underVendor(SILK, 157), 150, "157c nets 149c after the cut: below a 150c vendor price")
eq(ns.underVendor(SILK, 158), nil, "158c nets 150.1c: not below")
eq(ns.underVendor(SILK, 0), nil, "no price entered yet never warns")
eq(ns.underVendor(FISH, 1), nil, "an item without a vendor price never warns")
eq(ns.underVendor(nil, 1), nil, "no item never warns")

-- After a post -----------------------------------------------------------------------------------

C_AuctionHouse.PostCommodity({ id = SILK }, 2, 200, 100)
eq(#printed, 1, "a commodity posted below vendor warns in chat")
check(printed[1]:find("Posted 200 x Silk Cloth at 0g01s00c each", 1, true) ~= nil, "naming the item, count and price: " .. tostring(printed[1]))
check(printed[1]:find("you get 0g00s95c after the 5% cut, a vendor pays 0g01s50c", 1, true) ~= nil, "and both prices")
eq(onScreen[1], "WFL: Silk Cloth posted BELOW VENDOR price", "and in large text on screen")
eq(sounds, 1, "with a sound")

C_AuctionHouse.PostCommodity({ id = SILK }, 2, 200, 100)
eq(#printed, 1, "a second post of the item within 30 s does not repeat it")
eq(sounds, 1, "nor its sound")
T.now = T.now + 31
C_AuctionHouse.PostCommodity({ id = SILK }, 2, 200, 100)
eq(#printed, 2, "after 30 s it warns again")

T.now = T.now + 31
C_AuctionHouse.PostCommodity({ id = SILK }, 2, 200, 500)
C_AuctionHouse.PostCommodity({ id = FISH }, 2, 200, 1)
eq(#printed, 2, "a price above vendor, or no vendor price, says nothing")

C_AuctionHouse.PostItem({ id = SILK }, 2, 1, 50, 0)
eq(#printed, 3, "an item post without a buyout is judged by its bid")
check(printed[3]:find("Posted Silk Cloth at 0g00s50c", 1, true) ~= nil, "a single unit names no count: " .. tostring(printed[3]))

-- Legacy: prices per stack, the item in the sell slot.
T.now = T.now + 31
sellSlot = { "Silk Cloth", nil, 20, 1, true, 0, 0, 20, 40, SILK }
PostAuction(1000, 2000, 2, 20, 2)
eq(#printed, 4, "a legacy stack of 20 at 20s (1s each) warns")
check(printed[4]:find("Posted 40 x Silk Cloth at 0g01s00c each", 1, true) ~= nil, "counting every stack: " .. tostring(printed[4]))
T.now = T.now + 31
PostAuction(1000, 4000, 2, 20, 1)
eq(#printed, 4, "40s a stack of 20 (2s each) is fine")
check(pcall(PostAuction, 1, 1, 2, 0, 1), "a stack size of 0 is ignored")

-- A client without the raid warning API or sound kit falls back to the small error text.
local raidNotice, soundKit, soundsBefore = RaidNotice_AddMessage, SOUNDKIT, sounds
local errorText = {}
RaidNotice_AddMessage, SOUNDKIT = nil, nil
UIErrorsFrame = { AddMessage = function(_, s) errorText[#errorText + 1] = s end }
local printedBefore, onScreenBefore = #printed, #onScreen
T.now = T.now + 31
C_AuctionHouse.PostCommodity({ id = SILK }, 2, 200, 100)
eq(errorText[1], "WFL: Silk Cloth posted BELOW VENDOR price", "without raid warnings the error text shows it")
eq(#onScreen, onScreenBefore, "and nothing goes to the raid warning frame")
eq(sounds, soundsBefore, "without a sound kit it stays silent")
eq(#printed, printedBefore + 1, "the chat line still appears")
UIErrorsFrame = nil
T.now = T.now + 31
check(pcall(C_AuctionHouse.PostCommodity, { id = SILK }, 2, 200, 100), "with neither, posting does not error")
for _ = printedBefore + 1, #printed do table.remove(printed) end -- later checks count chat lines
RaidNotice_AddMessage, SOUNDKIT = raidNotice, soundKit

-- The sell frame -----------------------------------------------------------------------------------

local sell = { item = { id = SILK }, price = 100 }
function sell:GetItem() return self.item end
function sell:GetUnitPrice() return self.price end
AuctionHouseFrame = { CommoditiesSellFrame = sell }
fire("AUCTION_HOUSE_SHOW")
local w = assert(ns.sellWatcher(sell), "the commodity sell frame gets a watcher")
local tick = w.frame._scripts.OnUpdate
tick(w.frame, 1)
check(w.banner._shown, "a price below vendor shows the banner")
eq(w.banner.detail._text, "You get 0g00s95c each after the 5% cut. A vendor pays 0g01s50c.", "saying both prices")
eq(w.banner.title._text, "BELOW VENDOR PRICE", "under a big title")
w.banner._scripts.OnUpdate(w.banner, 0)
check(w.banner.border._alpha ~= nil, "the border pulses while shown")
sell.price = 1000
tick(w.frame, 0.1)
check(w.banner._shown, "refreshed at most every 0.25 s")
tick(w.frame, 0.2)
check(not w.banner._shown, "a price above vendor hides it")
sell.item = nil
sell.price = 1
tick(w.frame, 1)
check(not w.banner._shown, "an empty sell slot shows nothing")
function sell:GetUnitPrice() error("no price") end
check(pcall(tick, w.frame, 1), "an erroring frame method is caught")

fire("AUCTION_HOUSE_SHOW")
eq(ns.sellWatcher(sell), w, "reopening the AH reuses the watcher")

-- The client may not know the vendor price when the item lands in the slot: the banner appears once
-- it does, though neither the item nor the price changed.
local RUNE = 990077
NAMES[RUNE] = "Late Rune"
function sell:GetUnitPrice() return self.price end
sell.item, sell.price = { id = RUNE }, 100
tick(w.frame, 1)
check(not w.banner._shown, "no vendor price known yet: no banner")
VENDOR[RUNE] = 150
tick(w.frame, 1)
check(w.banner._shown, "the vendor price arriving later shows the banner")
eq(w.banner.detail._text, "You get 0g00s95c each after the 5% cut. A vendor pays 0g01s50c.", "with the late vendor price")

-- Legacy sell frame
AuctionFrameAuctions = { priceType = 2 }
AuctionFrame = {}
AuctionsStackSizeEntry = { GetNumber = function() return 20 end }
BuyoutPrice, StartPrice = { copper = 2000 }, { copper = 1000 }
function MoneyInputFrame_GetCopper(f) return f.copper end
AuctionHouseFrame = nil
fire("AUCTION_HOUSE_SHOW")
local lw = assert(ns.sellWatcher(AuctionFrameAuctions), "the legacy sell frame gets a watcher")
lw.frame._scripts.OnUpdate(lw.frame, 1)
check(lw.banner._shown, "20s a stack of 20 is below vendor")
AuctionFrameAuctions.priceType = 1
lw.frame._scripts.OnUpdate(lw.frame, 1)
check(not lw.banner._shown, "20s per unit is not")
BuyoutPrice.copper = 0
StartPrice.copper = 100
lw.frame._scripts.OnUpdate(lw.frame, 1)
check(lw.banner._shown, "without a buyout the start price counts")

-- The post may have emptied the slot: the item last seen there is judged. Once the sell frame
-- closes it no longer names the item for a later post (TSM's).
T.now = T.now + 31
sellSlot = {}
PostAuction(1000, 2000, 2, 20, 1)
eq(#printed, 5, "a post after the slot emptied is judged by the item last seen in it")
check(printed[5]:find("Silk Cloth", 1, true) ~= nil, "naming that item: " .. tostring(printed[5]))
lw.frame._scripts.OnHide(lw.frame)
check(not lw.banner._shown, "hiding the frame hides the banner")
T.now = T.now + 31
PostAuction(1000, 2000, 2, 20, 1)
eq(#printed, 5, "after the frame closed an empty slot names no item")

T.done()
