-- Records the auction house prices you see, for games with no Blizzard price feed (Forever,
-- Classic), into WowFlipLedgerDB.prices. The site turns them into the floor and history Retail gets
-- from Blizzard. Retail records nothing here (its prices come from the API).
--
-- Each hour of a market maps item ID strings to "offset|lowest|quantity|auctions". The offset
-- is seconds since the hour started, and lowest is copper per unit. Three sources:
--   * a commodity search (you open an item's listings): the exact lowest price, the total quantity
--     and the number of listings. Until the game holds every listing (it loads more as you scroll)
--     the quantity is partial, so the row counts 0 listings, like a browse, and a browse or a full
--     search of the same hour replaces it.
--   * browse results (the list you see before opening an item): the lowest price and total quantity
--     the game shows, auctions = 0
--   * a full scan of the whole auction house (Scan.lua): like a search, for every commodity at once
--
-- The key is "hour|m" (the hour's start time, and the market's index in d.markets, an append-only
-- list of "realm|house"), or the bare hour as a number while the realm or house is unknown.
--
-- Every client (Retail too) also keeps the newest lowest price per item and house in d.ahSeen
-- ("time|lowest|house" joined with ";", no house field when unknown), for the tooltip only; the
-- site does not read it.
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

-- Only Retail has a Blizzard feed.
ns.scansPrices = ns.hasHouses

-- The index in d.markets of this realm's house, added when new; nil while either is unknown.
function ns.market(house)
    local realm = house ~= "" and ns.realm() or ""
    if realm == "" then
        return nil
    end
    local d = ns.db()
    d.markets = d.markets or {}
    local name = realm .. "|" .. house
    for m, known in ipairs(d.markets) do
        if known == name then
            return m
        end
    end
    d.markets[#d.markets + 1] = name
    return #d.markets
end

local whole = ns.whole

local rowTime = ns.rowTime

-- The counts are session-local, per bucket key. Once tallied, a trim only looks at keys, even when
-- dropping rows.
local priceLog

local function hourStart(t)
    return floor(t / HOUR) * HOUR
end

local function oldestHour(now)
    return hourStart(now - KEEP_DAYS * DAY)
end

local function bucketKey(hour, market)
    return market and string.format("%d|%d", hour, market) or hour
end

-- The hour of a bucket key, or nil.
local function keyHour(key)
    return type(key) == "number" and key or tonumber((tostring(key):match("^(%d+)|%d+$")))
end

local function dropBucket(log, key)
    log.rows[key] = nil
    log.total = log.total - log.counts[key]
    log.counts[key] = nil
end

local function trim(log, now)
    local cutoff = oldestHour(now)
    for key in pairs(log.counts) do
        if keyHour(key) < cutoff then dropBucket(log, key) end
    end
    if log.total <= ns.MAX_PRICES then
        return
    end

    local buckets = {}
    for key in pairs(log.counts) do
        buckets[#buckets + 1] = { key = key, hour = keyHour(key), name = tostring(key) }
    end
    table.sort(buckets, function(a, b)
        if a.hour ~= b.hour then return a.hour < b.hour end
        return a.name < b.name
    end)
    for _, b in ipairs(buckets) do
        dropBucket(log, b.key)
        if log.total <= ns.MAX_PRICES then break end
    end
end

-- Adds or replaces the item's row in t's bucket (`at`, its bucketKey); trims nothing. A row without
-- listings counted (browse, partial search) never replaces one with them (full search, full scan).
-- False when nothing was written.
local function put(log, at, id, t, lowest, quantity, auctions)
    id, t, lowest, quantity, auctions = whole(id), whole(t), whole(lowest), whole(quantity), math.max(0, whole(auctions))
    if id < 1 or lowest < 1 or quantity < 1 then
        return false
    end

    local hour = hourStart(t)
    local offset = t - hour
    local key = string.format("%d", id)
    local bucket = log.rows[at]
    if not bucket then
        bucket = {}
        log.rows[at], log.counts[at] = bucket, 0
    end
    local old = bucket[key]
    local oldAuctions = type(old) == "string" and tonumber(old:match("|(%d+)$"))
    if oldAuctions and oldAuctions > 0 and (auctions == 0 or (rowTime(old) or 0) > offset) then
        return false
    end
    if old == nil then
        log.counts[at] = log.counts[at] + 1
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
    for key, bucket in pairs(rows) do
        local hour = keyHour(key)
        if hour and hour >= cutoff and type(bucket) == "table" then
            local n = 0
            for _ in pairs(bucket) do n = n + 1 end
            log.counts[key] = n
            log.total = log.total + n
        else
            rows[key] = nil
        end
    end
    for _, row in ipairs(flat) do
        local t, id, low, qty, auctions = row:match("^(%d+)|(%d+)|(%d+)|(%d+)|(%d+)$")
        t = tonumber(t)
        if t and t >= cutoff then put(log, hourStart(t), id, t, low, qty, auctions) end
    end
    d.prices = rows
    priceLog = log
    return log
end

-- market is where the rows were seen (ns.market), nil for unknown. A full scan can
-- feed several chunks before trimming on its final call.
function ns.addPrices(rows, t, moreChunks, market)
    if not ns.scansPrices() then
        return 0
    end
    local now = time()
    local log = loadPrices(ns.db(), now)
    local at = bucketKey(hourStart(whole(t)), market)
    local n = 0
    for _, r in ipairs(rows) do
        if put(log, at, r[1], t, r[2], r[3], r[4]) then
            n = n + 1
        end
    end
    if not moreChunks then trim(log, now) end
    return n
end

-- Records one scan. Prices are copper per unit; quantity the units listed.
function ns.addPrice(id, t, lowest, quantity, auctions, market)
    ns.addPrices({ { id, lowest, quantity, auctions } }, t, nil, market)
end

-- An item's d.ahSeen string as { t, lowest, house } entries, and back.
local function parseSeen(s)
    local out = {}
    if type(s) == "string" then
        for t, lowest, house in (s .. ";"):gmatch("(%d+)|(%d+)|?(%l?);") do
            out[#out + 1] = { t = tonumber(t), lowest = tonumber(lowest), house = house }
        end
    end
    return out
end

local function seenEntry(t, lowest, house)
    return string.format("%d|%.0f", t, lowest) .. (house ~= "" and ("|" .. house) or "")
end

local function joinSeen(entries)
    local out = {}
    for i, e in ipairs(entries) do
        out[i] = seenEntry(e.t, e.lowest, e.house)
    end
    return table.concat(out, ";")
end

-- The newest lowest price seen for an item in a house (nil or "" unknown), for the tooltip.
function ns.noteSeen(id, t, lowest, seen, house)
    id, t, lowest = whole(id), whole(t), whole(lowest)
    if id < 1 or lowest < 1 then
        return
    end
    seen = seen or ns.db().ahSeen
    house = house or ""
    local old = seen[id]
    -- Nearly every item has one house: no tables for it, as a full scan comes here per commodity.
    if type(old) ~= "string" or (not old:find(";", 1, true) and (old:match("|(%l)$") or "") == house) then
        local oldT = type(old) == "string" and rowTime(old)
        if not oldT or oldT <= t then
            seen[id] = seenEntry(t, lowest, house)
        end
        return
    end
    local entries = parseSeen(old)
    local mine
    for _, e in ipairs(entries) do
        if e.house == house then
            mine = e
        end
    end
    if not mine then
        mine = { house = house }
        entries[#entries + 1] = mine
    elseif mine.t > t then
        return
    end
    mine.t, mine.lowest = t, lowest
    seen[id] = joinSeen(entries)
end

-- The item's last sightings, { t, lowest, house } in ns.HOUSE_ORDER; empty when never seen.
function ns.seenByHouse(id)
    local d = WowFlipLedgerDB
    local entries = parseSeen(type(d) == "table" and type(d.ahSeen) == "table" and d.ahSeen[id])
    local out = {}
    for _, house in ipairs(ns.HOUSE_ORDER) do
        for _, e in ipairs(entries) do
            if e.house == house then
                out[#out + 1] = e
            end
        end
    end
    return out
end

-- Drops sightings older than SEEN_DAYS and keeps the MAX_SEEN_ITEMS items seen last.
local function trimSeen(d, now)
    local seen = d.ahSeen
    local cutoff = now - SEEN_DAYS * DAY
    local n, newest = 0, {}
    for id, s in pairs(seen) do
        local fresh, all = {}, parseSeen(s)
        for _, e in ipairs(all) do
            if e.t >= cutoff then
                fresh[#fresh + 1] = e
                newest[id] = math.max(newest[id] or 0, e.t)
            end
        end
        if #fresh == 0 then
            seen[id] = nil
        else
            n = n + 1
            if #fresh < #all then
                seen[id] = joinSeen(fresh)
            end
        end
    end
    if n <= ns.MAX_SEEN_ITEMS then
        return
    end
    local kept = {}
    for id, t in pairs(newest) do
        kept[#kept + 1] = { id = id, t = t }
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
    local house = ns.resultsHouse()
    ns.noteSeen(id, now, lowest, nil, house)
    if not (okFull and full) then
        auctions = 0 -- partial: put() keeps a full search or full scan of the hour over it
    end
    ns.addPrice(id, now, lowest, quantity, auctions, ns.market(house))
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

-- The browse list the game shows: lowest price and total quantity per item, seen in house.
function ns.scanBrowse(house)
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
            ns.noteSeen(key.itemID, now, r.minPrice, nil, house)
            rows[#rows + 1] = { key.itemID, r.minPrice, r.totalQuantity, 0 }
        end
    end
    ns.addPrices(rows, now, nil, ns.market(house))
end

-- Browse results arrive in many small events; read them once things have settled,
-- as the house of the newest event.
local waiting, browsed
local function onBrowse()
    browsed = ns.resultsHouse()
    if waiting then
        return
    end

    waiting = true
    C_Timer.After(1, function()
        waiting = false
        ns.scanBrowse(browsed)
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
