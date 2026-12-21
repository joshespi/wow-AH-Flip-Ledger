-- Records the auction house prices you see, for games with no Blizzard price feed (Forever,
-- Classic), into WowFlipLedgerDB.prices. The site turns them into the floor and history Retail gets
-- from Blizzard. Retail records nothing here (its prices come from the API).
--
-- Each hour (its start time) maps item ID strings to "offset|lowest|quantity|auctions". The offset
-- is seconds since the hour started, and lowest is copper per unit. Three sources:
--   * a commodity search (you open an item's listings): the exact lowest price, the total quantity
--     and the number of listings. Until the game holds every listing (it loads more as you scroll)
--     the quantity is partial, so the row counts 0 listings, like a browse, and a browse or a full
--     search of the same hour replaces it.
--   * browse results (the list you see before opening an item): the lowest price and total quantity
--     the game shows, auctions = 0
--   * a full scan of the whole auction house (Scan.lua): like a search, for every commodity at once
--
-- Every client (Retail too) also keeps the newest lowest price per item in d.ahSeen
-- ("time|lowest"), for the tooltip only; the site does not read it.
local ADDON, ns = ...

-- Room for daily full scans (thousands of items each) over the two weeks kept.
ns.MAX_PRICES = 150000
local KEEP_DAYS = 14
local HOUR = ns.HOUR
local DAY = ns.DAY
local MAX_RESULTS = 2000
-- Room for every commodity a full scan sees.
ns.MAX_SEEN_ITEMS = 20000
local SEEN_DAYS = 30
local floor = math.floor

-- Retail interface numbers have six digits; every other client has no Blizzard feed.
function ns.scansPrices()
    local toc = ns.interface()
    return toc ~= nil and toc < 100000
end

local whole = ns.whole

local rowTime = ns.rowTime

-- The counts are session-local. Once tallied, a trim only looks at hours, even when dropping rows.
local priceLog

local function hourStart(t)
    return floor(t / HOUR) * HOUR
end

local function oldestHour(now)
    return hourStart(now - KEEP_DAYS * DAY)
end

local function dropHour(log, hour)
    log.rows[hour] = nil
    log.total = log.total - log.counts[hour]
    log.counts[hour] = nil
end

local function trim(log, now)
    local cutoff = oldestHour(now)
    for hour in pairs(log.counts) do
        if hour < cutoff then dropHour(log, hour) end
    end
    if log.total <= ns.MAX_PRICES then
        return
    end

    local hours = {}
    for hour in pairs(log.counts) do
        hours[#hours + 1] = hour
    end
    table.sort(hours)
    for _, hour in ipairs(hours) do
        dropHour(log, hour)
        if log.total <= ns.MAX_PRICES then break end
    end
end

-- Adds or replaces the item's row of the hour; trims nothing. A row without listings counted
-- (browse, partial search) never replaces one with them (full search, full scan). False when
-- nothing was written.
local function put(log, id, t, lowest, quantity, auctions)
    id, t, lowest, quantity, auctions = whole(id), whole(t), whole(lowest), whole(quantity), math.max(0, whole(auctions))
    if id < 1 or lowest < 1 or quantity < 1 then
        return false
    end

    local hour = hourStart(t)
    local offset = t - hour
    local key = string.format("%d", id)
    local bucket = log.rows[hour]
    if not bucket then
        bucket = {}
        log.rows[hour], log.counts[hour] = bucket, 0
    end
    local old = bucket[key]
    local oldAuctions = type(old) == "string" and tonumber(old:match("|(%d+)$"))
    if oldAuctions and oldAuctions > 0 and (auctions == 0 or (rowTime(old) or 0) > offset) then
        return false
    end
    if old == nil then
        log.counts[hour] = log.counts[hour] + 1
        log.total = log.total + 1
    end
    bucket[key] = string.format("%d|%.0f|%d|%d", offset, lowest, quantity, auctions)
    return true
end

local function loadPrices(d, now)
    local rows = d.prices
    if priceLog and priceLog.rows == rows then
        return priceLog
    end
    if type(rows) ~= "table" then rows = {} end

    local cutoff = oldestHour(now)
    -- Flat rows (before 1.3.0, or 1.2.0 appending to a bucketed save) are merged into the hours.
    local flat = {}
    for k, v in pairs(rows) do
        if type(k) == "number" and type(v) == "string" then flat[#flat + 1] = k end
    end
    table.sort(flat)
    for i, k in ipairs(flat) do
        flat[i], rows[k] = rows[k], nil
    end
    local log = { rows = rows, counts = {}, total = 0 }
    for hour, bucket in pairs(rows) do
        if type(hour) == "number" and hour >= cutoff and type(bucket) == "table" then
            local n = 0
            for _ in pairs(bucket) do n = n + 1 end
            log.counts[hour] = n
            log.total = log.total + n
        else
            rows[hour] = nil
        end
    end
    for _, row in ipairs(flat) do
        local t, id, low, qty, auctions = row:match("^(%d+)|(%d+)|(%d+)|(%d+)|(%d+)$")
        t = tonumber(t)
        if t and t >= cutoff then put(log, id, t, low, qty, auctions) end
    end
    d.prices = rows
    priceLog = log
    return log
end

-- A full scan can feed several chunks before trimming on its final call.
function ns.addPrices(rows, t, moreChunks)
    if not ns.scansPrices() then
        return 0
    end
    local now = time()
    local log = loadPrices(ns.db(), now)
    local n = 0
    for _, r in ipairs(rows) do
        if put(log, r[1], t, r[2], r[3], r[4]) then
            n = n + 1
        end
    end
    if not moreChunks then trim(log, now) end
    return n
end

-- Records one scan. Prices are copper per unit; quantity the units listed.
function ns.addPrice(id, t, lowest, quantity, auctions)
    ns.addPrices({ { id, lowest, quantity, auctions } }, t)
end

-- The newest lowest price seen for an item, for the tooltip.
function ns.noteSeen(id, t, lowest, seen)
    id, t, lowest = whole(id), whole(t), whole(lowest)
    if id < 1 or lowest < 1 then
        return
    end
    seen = seen or ns.db().ahSeen
    local old = seen[id]
    local oldT = old and rowTime(old)
    if not oldT or oldT <= t then
        seen[id] = string.format("%d|%.0f", t, lowest)
    end
end

-- Time and lowest price last seen; nil when never seen.
function ns.lastSeen(id)
    local d = WowFlipLedgerDB
    local s = type(d) == "table" and type(d.ahSeen) == "table" and d.ahSeen[id]
    if type(s) ~= "string" then
        return nil
    end
    local t, lowest = s:match("^(%d+)|(%d+)$")
    if t then
        return tonumber(t), tonumber(lowest)
    end
end

-- Drops prices older than SEEN_DAYS and keeps the newest MAX_SEEN_ITEMS.
local function trimSeen(d, now)
    local seen = d.ahSeen
    local cutoff = now - SEEN_DAYS * DAY
    local n = 0
    for id, s in pairs(seen) do
        local t = type(s) == "string" and rowTime(s)
        if t and t >= cutoff then
            n = n + 1
        else
            seen[id] = nil
        end
    end
    if n <= ns.MAX_SEEN_ITEMS then
        return
    end
    local kept = {}
    for id, s in pairs(seen) do
        kept[#kept + 1] = { id = id, t = rowTime(s) }
    end
    table.sort(kept, function(a, b) return a.t > b.t end)
    for i = ns.MAX_SEEN_ITEMS + 1, #kept do
        seen[kept[i].id] = nil
    end
end

-- A commodity search finished: read the listings the game now holds for the item.
function ns.onCommodityResults(id)
    local ah = C_AuctionHouse
    id = tonumber(id)
    if not (id and ah and ah.GetNumCommoditySearchResults and ah.GetCommoditySearchResultInfo) then
        return
    end

    local ok, lowest, quantity, auctions = pcall(function()
        local n = math.min(ah.GetNumCommoditySearchResults(id) or 0, MAX_RESULTS)
        local low, qty = nil, 0

        for i = 1, n do
            local r = ah.GetCommoditySearchResultInfo(id, i)
            if not r then
                break
            end
            if r.unitPrice and (not low or r.unitPrice < low) then
                low = r.unitPrice
            end
            qty = qty + (r.quantity or 0)
        end

        return low, qty, n
    end)

    if not (ok and lowest) then
        return
    end

    local okFull, full = pcall(ah.HasFullCommoditySearchResults or function() return true end, id)
    local now = time()
    ns.noteSeen(id, now, lowest)
    if not (okFull and full) then
        auctions = 0 -- partial: put() keeps a full search or full scan of the hour over it
    end
    ns.addPrice(id, now, lowest, quantity, auctions)
end

-- The game's commodity status of an item key: true, false, or nil while it is Unknown (the client
-- does not have the item's data yet) or the API is missing.
local function commodityStatus(ah, key)
    if ah.GetItemCommodityStatus and Enum and Enum.ItemCommodityStatus then
        local ok, status = pcall(ah.GetItemCommodityStatus, key)
        if ok and status ~= nil and status ~= Enum.ItemCommodityStatus.Unknown then
            return status == Enum.ItemCommodityStatus.Commodity
        end
    end
    return nil
end

-- Weapons, armor and battle pets differ by item level, suffix or species under one id; everything
-- else is priced by its id. The game's commodity status wins where the client has it; otherwise the
-- item's class decides (browse and full scan share this). The key is optional.
local NOT_COMMODITY = { [2] = true, [4] = true, [17] = true }

function ns.isCommodity(id, key)
    local ah = C_AuctionHouse
    if ah then
        if not key and ah.MakeItemKey then
            local ok, made = pcall(ah.MakeItemKey, id)
            key = ok and made or nil
        end
        local status = key and commodityStatus(ah, key)
        if status ~= nil then
            return status
        end
    end

    local instant = (C_Item and C_Item.GetItemInfoInstant) or GetItemInfoInstant
    if not instant then
        return false
    end
    local ok, _, _, _, _, _, classID = pcall(instant, id)
    return ok and classID ~= nil and not NOT_COMMODITY[classID]
end

-- The browse list the game shows: lowest price and total quantity per item.
function ns.scanBrowse()
    local ah = C_AuctionHouse
    if not (ah and ah.GetBrowseResults) then
        return
    end

    local ok, results = pcall(ah.GetBrowseResults)
    if not (ok and type(results) == "table") then
        return
    end

    local now, rows = time(), {}
    for i = 1, math.min(#results, MAX_RESULTS * 5) do
        local r = results[i]
        local key = type(r) == "table" and r.itemKey
        if key and key.itemID and r.minPrice and r.totalQuantity and ns.isCommodity(key.itemID, key) then
            ns.noteSeen(key.itemID, now, r.minPrice)
            rows[#rows + 1] = { key.itemID, r.minPrice, r.totalQuantity, 0 }
        end
    end
    ns.addPrices(rows, now)
end

-- Browse results arrive in many small events; read them once things have settled.
local waiting
local function onBrowse()
    if waiting then
        return
    end

    waiting = true
    C_Timer.After(1, function()
        waiting = false
        ns.scanBrowse()
    end)
end

function ns.priceStatus()
    local d = ns.db()
    local now = time()
    local n = d.prices and loadPrices(d, now).total or 0
    local full = d.fullScanAt and (", last full scan " .. ns.ageText(now - d.fullScanAt)) or ""
    return string.format("Prices: %d scans recorded%s%s.", n, full, ns.scansPrices() and "" or " (not used on Retail)")
end

-- Wiring -------------------------------------------------------------------------------------

local function onCommodity(_, id)
    ns.onCommodityResults(id)
end

ns.on("COMMODITY_SEARCH_RESULTS_UPDATED", onCommodity)
ns.on("COMMODITY_SEARCH_RESULTS_ADDED", onCommodity)
ns.on("AUCTION_HOUSE_BROWSE_RESULTS_UPDATED", onBrowse)
ns.on("AUCTION_HOUSE_BROWSE_RESULTS_ADDED", onBrowse)
local function trimPrices(d, now)
    if d.prices then trim(loadPrices(d, now), now) end
end

ns.on("PLAYER_LOGIN", function()
    local d = ns.db()
    local now = time()
    trimPrices(d, now)
    trimSeen(d, now)
end)
-- Runs before WoW saves the file.
ns.on("PLAYER_LOGOUT", function()
    trimPrices(ns.db(), time())
end)
