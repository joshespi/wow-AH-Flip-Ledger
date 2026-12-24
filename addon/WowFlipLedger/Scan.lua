-- Full auction house scan, for games with no Blizzard price feed (Forever, Classic): asks the server
-- for every auction at once and records each commodity's lowest unit price, quantity and auction
-- count into d.prices (Prices.lua), like a search of every item. Started with the "Full scan" button
-- on the auction house or /wfl scan.
--
-- The server allows one such query every 15 minutes. Two APIs:
--   * modern auction house (C_AuctionHouse): ReplicateItems, then REPLICATE_ITEM_LIST_UPDATE;
--     the rows stay until the next replicate, so they are read in chunks to keep the client smooth;
--     if the auction house closes mid-read the scan goes on only while the row count is unchanged
--   * legacy (Classic Era): QueryAuctionItems(..., getAll), then AUCTION_ITEM_LIST_UPDATE; any
--     other query replaces the list, so it is read at once. A late update of an earlier browse
--     query must not pass for the answer: only a whole list (batch == total, more than one
--     browse page) counts, anything else is ignored.
-- Both return the same row shape: count 3rd, buyout (whole stack) 10th, item id 17th.
-- Unverified on a real client.
local ADDON, ns = ...

ns.SCAN_COOLDOWN = 15 * 60
ns.SCAN_CHUNK = 5000
local STORE_CHUNK = 250
local TIMEOUT = 90
local MAX_ROWS = 1000000
local floor = math.floor

local ahOpen = false
-- nil, or the running scan: api, house and market (where it started), items so far, and once
-- answered n (rows), t (time), i (next row)
local state
local button

local function modern()
    local ah = C_AuctionHouse
    return ah and ah.ReplicateItems and ah.GetNumReplicateItems and ah.GetReplicateItemInfo and ah
end

local function legacy()
    return QueryAuctionItems and GetNumAuctionItems and GetAuctionItemInfo and true
end

-- Seconds until the server allows another full scan (0 when it may).
function ns.scanWait()
    local last = ns.db().fullScanAt
    return math.max(0, last and (last + ns.SCAN_COOLDOWN - time()) or 0)
end

local function waitText(s)
    return s >= 60 and (math.ceil(s / 60) .. " min") or (s .. " s")
end

local function cooldownText()
    return "The server allows one full scan every " .. waitText(ns.SCAN_COOLDOWN)
end

local function retryText()
    return cooldownText() .. "; try again later."
end

local elapsed = 0
local function updateCooldown(_, dt)
    elapsed = elapsed + dt
    if elapsed >= 1 then
        elapsed = 0
        ns.refreshScanButton()
    end
end

function ns.refreshScanButton()
    if not button then
        return
    end
    local wait = ns.scanWait()
    button:SetScript("OnUpdate", ahOpen and not state and wait > 0 and updateCooldown or nil)
    if state then
        button:SetText("Scanning...")
        button:Disable()
    elseif wait > 0 then
        button:SetText("Scan in " .. waitText(wait))
        button:Disable()
    else
        button:SetText("Full scan")
        button:Enable()
    end
end

local function finish(msg)
    state = nil
    ns.print(msg)
    ns.refreshScanButton()
end

-- Wraps a timer or event step: an error ends the scan it ran for (a stale step does nothing).
local function guarded(f)
    return function(...)
        local s = state
        local ok, err = pcall(f, ...)
        if not ok and s and state == s then
            finish("Full scan failed: " .. tostring(err) .. ". " .. retryText())
        end
    end
end

-- Groups the rows read so far by item: lowest unit price, quantity, auctions.
local function addRow(items, count, buyout, id)
    count, buyout, id = tonumber(count), tonumber(buyout), tonumber(id)
    if not (count and buyout and id) or count < 1 or buyout < 1 or id < 1 then
        return -- bid-only auctions have no price to record
    end
    local unit = floor(buyout / count)
    local it = items[id]
    if it then
        if unit < it[2] then it[2] = unit end
        it[3] = it[3] + count
        it[4] = it[4] + 1
    else
        items[id] = { id, unit, count, 1 }
    end
end

local storeStep, readStep

local function storeChunk()
    local s = state
    if not s then
        return
    end
    local rows, seen = {}, ns.db().ahSeen
    for i = 1, STORE_CHUNK do
        local id, it = next(s.items, s.cursor)
        s.cursor = id
        if not id then break end
        if ns.isCommodity(id) then
            rows[#rows + 1] = it
            ns.noteSeen(id, s.t, it[2], seen, s.house)
        else
            s.skipped = s.skipped + 1
        end
    end
    s.recorded = s.recorded + ns.addPrices(rows, s.t, s.cursor ~= nil, s.market)
    if s.cursor then
        C_Timer.After(0, storeStep)
    else
        s.items = nil -- the timeout still holds s
        finish(string.format("Full scan: %d auctions, %d commodities recorded (%d other items skipped). Saved at logout or /reload.", s.n, s.recorded, s.skipped))
    end
end

-- Resume past a broken row without replaying the good rows in its chunk.
local function readRows(s, info, last)
    while s.i <= last do
        local _, _, count, _, _, _, _, _, _, buyout, _, _, _, _, _, _, id = info(s.i)
        addRow(s.items, count, buyout, id)
        s.i = s.i + 1
    end
end

local function readChunk(s, info, last)
    while s.i <= last and not pcall(readRows, s, info, last) do
        s.i = s.i + 1
    end
end

-- Replicate rows are numbered from 0.
local function readModern()
    local s = state
    local ah = modern()
    if not (s and ah) then
        return
    end
    if s.closed then
        local ok, n = pcall(ah.GetNumReplicateItems)
        if not (ok and tonumber(n) == s.n) then
            finish("Full scan stopped: the auction house was closed before it was read.")
            return
        end
    end
    local last = math.min(s.i + ns.SCAN_CHUNK, s.n) - 1
    readChunk(s, ah.GetReplicateItemInfo, last)
    if s.i < s.n then
        C_Timer.After(0, readStep)
    else
        C_Timer.After(0, storeStep)
    end
end

storeStep, readStep = guarded(storeChunk), guarded(readModern)

-- The running scan of this api while it waits for the server's answer, else nil.
local function awaiting(api)
    local s = state
    return s and s.api == api and not s.n and s or nil
end

-- Records the answer's row count n and first row index; the running scan if it has rows, else nil.
local function answered(api, n, first)
    local s = awaiting(api)
    if not s then
        return nil
    end
    s.n = math.min(tonumber(n) or 0, MAX_ROWS)
    s.t, s.i = time(), first
    if s.n < 1 then
        finish("Full scan returned nothing. " .. retryText())
        return nil
    end
    return s
end

local function onReplicate()
    local ah = modern()
    if not (ah and awaiting("modern")) then
        return
    end
    local ok, n = pcall(ah.GetNumReplicateItems)
    if answered("modern", ok and n, 0) then
        readModern()
    end
end

local BROWSE_PAGE = 50

local function onLegacyList()
    if not awaiting("legacy") then
        return
    end
    local ok, batch, total = pcall(GetNumAuctionItems, "list")
    batch, total = tonumber(batch), tonumber(total)
    if not (ok and batch and batch == total and batch > BROWSE_PAGE) then
        return -- not the full list (a late browse page); keep waiting
    end
    local s = answered("legacy", batch, 1)
    if not s then
        return
    end
    readChunk(s, function(i) return GetAuctionItemInfo("list", i) end, s.n)
    C_Timer.After(0, storeStep)
end

-- Starts a full scan; returns false and a reason when it can't.
function ns.startFullScan()
    if not ns.scansPrices() then
        return false, "Full scans are for Forever. Retail prices come from Blizzard on the site."
    elseif state then
        return false, "A full scan is already running."
    elseif not ahOpen then
        return false, "Open the auction house first."
    end

    local wait = ns.scanWait()
    if wait > 0 then
        return false, cooldownText() .. ". Next in " .. waitText(wait) .. "."
    end

    local api
    if modern() then
        api = "modern"
    elseif legacy() then
        if CanSendAuctionQuery then
            local _, canAll = CanSendAuctionQuery()
            if not canAll then
                return false, "The server is not ready for a full scan yet. Try again in a few minutes."
            end
        end
        api = "legacy"
    else
        return false, "This client has no full scan."
    end

    local s = { api = api, house = ns.house(), market = ns.market(ns.house()), items = {}, recorded = 0, skipped = 0 }
    state = s

    local ok = pcall(function()
        if api == "modern" then
            C_AuctionHouse.ReplicateItems()
        else
            QueryAuctionItems("", nil, nil, 0, nil, nil, true)
        end
    end)
    if not ok then
        state = nil
        return false, "The game refused the full scan."
    end
    ns.db().fullScanAt = time()

    ns.refreshScanButton()
    C_Timer.After(TIMEOUT, function()
        if state == s and not s.n then
            finish("Full scan got no answer. " .. retryText())
        end
    end)
    return true, "Full scan started. The game may pause for a moment."
end

function ns.fullScanCommand()
    local _, msg = ns.startFullScan()
    ns.print(msg)
end

-- Button --------------------------------------------------------------------------------------

local function makeButton()
    local parent = AuctionHouseFrame or AuctionFrame
    if button or not parent or not ns.scansPrices() then
        return
    end
    button = CreateFrame("Button", "WowFlipLedgerScanButton", parent, "UIPanelButtonTemplate")
    button:SetSize(110, 22)
    button:SetPoint("TOPRIGHT", parent, "TOPRIGHT", -30, -1)
    button:SetScript("OnClick", ns.fullScanCommand)
end

ns.on("AUCTION_HOUSE_SHOW", function()
    ahOpen = true
    makeButton()
    ns.refreshScanButton()
end)
ns.on("AUCTION_HOUSE_CLOSED", function()
    ahOpen = false
    if state and not state.n then
        finish("Full scan stopped: the auction house was closed.")
        return
    end
    if state then
        state.closed = true -- readModern checks the rows are still there
    end
    if button then
        button:SetScript("OnUpdate", nil)
    end
end)
ns.on("REPLICATE_ITEM_LIST_UPDATE", guarded(onReplicate))
ns.on("AUCTION_ITEM_LIST_UPDATE", guarded(onLegacyList))
