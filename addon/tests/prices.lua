-- Drives Prices.lua under Lua 5.1 with stubbed WoW APIs, as a Forever client and as Retail.
-- Run with addon/tests/run.sh.
local ADDON_DIR = assert(arg[1], "usage: lua prices.lua <addon dir>")

local T = dofile((arg[0]:match("^(.*)[/\]") or ".") .. "/harness.lua")
local check, eq = T.check, T.eq

T.stubClock()
local NOW = T.now
local HOUR = 3600
local toc = 16001
function GetBuildInfo() return "1.60.1", "70790", "Nov 4 2026", toc end
function GetNormalizedRealmName() return "Realm" end
function GetTime() return 1 end

local frame = { registered = {} }
function CreateFrame()
    function frame:RegisterEvent(e) self.registered[e] = true end
    function frame:SetScript(name, f) self[name] = f end
    return frame
end
local function fire(event, ...) frame.OnEvent(frame, event, ...) end
function hooksecurefunc() end

Enum = { ItemCommodityStatus = { Unknown = 0, Item = 1, Commodity = 2 } }
local CLASS = { [2774] = 7, [5001] = 2, [6000] = 7, [6001] = 2, [2589] = 7 }
C_Item = { GetItemInfoInstant = function(id) return id, "", "", "", 0, CLASS[id] end }
local listings = {}
local partial = {}
local browse = {}
C_AuctionHouse = {
    GetNumCommoditySearchResults = function(id) return #(listings[id] or {}) end,
    GetCommoditySearchResultInfo = function(id, i) return (listings[id] or {})[i] end,
    HasFullCommoditySearchResults = function(id) return not partial[id] end,
    GetBrowseResults = function() return browse end,
    GetItemCommodityStatus = function(key)
        if key.uncached then return 0 end
        return key.commodity == false and 1 or 2
    end,
}

local ns = T.load(ADDON_DIR, { "Core.lua", "Recorder.lua", "Prices.lua", "Scan.lua" })
local MAX_PRICES, MAX_SEEN_ITEMS = ns.MAX_PRICES, ns.MAX_SEEN_ITEMS
local parser = assert(io.open(ADDON_DIR .. "/../../src/app/Services/AddonParser.php"))
local cap = assert(parser:read("*a"):match("const%s+MAX_PRICE_ROWS%s*=%s*([%d_]+)%s*;"), "missing parser price cap")
parser:close()
check(ns.MAX_PRICES <= tonumber((cap:gsub("_", ""))), "the parser accepts every retained price row")

fire("PLAYER_LOGIN")
local d = ns.db()

local function price(id, t)
    local bucket = d.prices[t - t % HOUR]
    return bucket and bucket[tostring(id)]
end

local function priceCount()
    local n = 0
    for _, bucket in pairs(d.prices or {}) do
        for _ in pairs(bucket) do n = n + 1 end
    end
    return n
end

check(ns.scansPrices(), "Forever scans prices")
for _, e in ipairs({ "COMMODITY_SEARCH_RESULTS_UPDATED", "COMMODITY_SEARCH_RESULTS_ADDED", "AUCTION_HOUSE_BROWSE_RESULTS_UPDATED", "AUCTION_HOUSE_BROWSE_RESULTS_ADDED" }) do
    check(frame.registered[e], e .. " is listened to")
end

-- A commodity search: lowest unit price, total quantity, listings.
listings[2770] = { { unitPrice = 150, quantity = 20 }, { unitPrice = 160, quantity = 300 }, { unitPrice = 175, quantity = 5 } }
fire("COMMODITY_SEARCH_RESULTS_UPDATED", 2770)
eq(priceCount(), 1, "one scan recorded")
eq(price(2770, NOW), string.format("%d|150|325|3", NOW % HOUR), "offset|lowest|quantity|auctions keyed by hour and item")

-- A rescan in the same hour replaces it.
T.now = NOW + 600
listings[2770] = { { unitPrice = 140, quantity = 10 } }
fire("COMMODITY_SEARCH_RESULTS_UPDATED", 2770)
eq(priceCount(), 1, "same item, same hour: still one row")
eq(price(2770, NOW + 600), string.format("%d|140|10|1", (NOW + 600) % HOUR), "the newest scan of the hour wins")

-- The next hour is a new row.
T.now = NOW + 2 * HOUR
fire("COMMODITY_SEARCH_RESULTS_UPDATED", 2770)
eq(priceCount(), 2, "a new hour adds a row")

-- Browse results: commodities only, and a search of the hour is kept over a browse.
browse = {
    { itemKey = { itemID = 2771 }, minPrice = 900, totalQuantity = 4000 },
    { itemKey = { itemID = 2770 }, minPrice = 999, totalQuantity = 1 },
    { itemKey = { itemID = 5000, commodity = false }, minPrice = 5, totalQuantity = 1 },
    { itemKey = { itemID = 2772 }, minPrice = 0, totalQuantity = 5 },
}
fire("AUCTION_HOUSE_BROWSE_RESULTS_UPDATED")
eq(priceCount(), 3, "one new item from the browse; gear, a zero price and a searched item are not added")
eq(price(2771, NOW + 2 * HOUR), string.format("%d|900|4000|0", (NOW + 2 * HOUR) % HOUR), "a browse row has no listing count")
eq(price(2770, NOW + 2 * HOUR), string.format("%d|140|10|1", (NOW + 2 * HOUR) % HOUR), "the exact search of the hour is kept")

-- Browse rows the client has no data for yet (status Unknown) fall back to the item's class.
browse = {
    { itemKey = { itemID = 2774, uncached = true }, minPrice = 50, totalQuantity = 70 },
    { itemKey = { itemID = 5001, uncached = true }, minPrice = 5, totalQuantity = 1 },
}
fire("AUCTION_HOUSE_BROWSE_RESULTS_UPDATED")
eq(priceCount(), 4, "an uncached commodity is kept, uncached gear (by class) is not")
eq(price(2774, NOW + 2 * HOUR), string.format("%d|50|70|0", (NOW + 2 * HOUR) % HOUR), "uncached commodity row")

-- A search the game has not fully loaded counts no listings, so a browse can replace it, and the
-- rest of the listings arriving (RESULTS_ADDED) makes it a full search.
partial[2775] = true
listings[2775] = { { unitPrice = 30, quantity = 100 } }
fire("COMMODITY_SEARCH_RESULTS_UPDATED", 2775)
eq(price(2775, NOW + 2 * HOUR), string.format("%d|30|100|0", (NOW + 2 * HOUR) % HOUR), "a partial search counts no listings")
partial[2775] = nil
listings[2775][2] = { unitPrice = 35, quantity = 900 }
fire("COMMODITY_SEARCH_RESULTS_ADDED", 2775)
eq(price(2775, NOW + 2 * HOUR), string.format("%d|30|1000|2", (NOW + 2 * HOUR) % HOUR), "the full search replaces it")
eq(priceCount(), 5, "still one row for the hour")

-- Nothing is recorded for empty or broken results.
listings[2773] = {}
fire("COMMODITY_SEARCH_RESULTS_UPDATED", 2773)
fire("COMMODITY_SEARCH_RESULTS_UPDATED", nil)
eq(priceCount(), 5, "an empty search records nothing")

-- Login migrates flat rows, preserving timestamps, and drops hours outside the retention window.
local day = ns.DAY
local hour = NOW - NOW % HOUR
local boundary = hour - 14 * day
local function legacyRow(id, t, low, auctions)
    return string.format("%d|%d|%d|5|%d", t, id, low, auctions)
end

T.now = NOW
d.prices = {
    legacyRow(2, NOW, 100, 1),
    legacyRow(1, boundary - 1, 110, 1),
    legacyRow(3, boundary, 120, 1),
    legacyRow(4, boundary + HOUR - 1, 130, 0),
    legacyRow(2, NOW - 1, 140, 1),
    legacyRow(2, NOW + 1, 150, 0),
}
fire("PLAYER_LOGIN")
eq(priceCount(), 3, "migration keeps one row per item per retained hour")
eq(d.prices[boundary - HOUR], nil, "login drops the expired hour even if written out of order")
eq(price(3, boundary), "0|120|5|1", "login keeps the whole cutoff hour")
eq(price(4, boundary), "3599|130|5|0", "the last second of the cutoff hour belongs to that hour")
eq(price(2, NOW), string.format("%d|100|5|1", NOW % HOUR), "migration keeps the newer full result")
check(ns.priceStatus():find("3 scans", 1, true) ~= nil, "status counts migrated rows")
local migrated = d.prices
fire("PLAYER_LOGIN")
eq(d.prices, migrated, "the migrated table is reused on login")

-- A second legacy file migrates as well.
d.prices = { legacyRow(2, NOW, 100, 1) }
fire("PLAYER_LOGIN")
eq(price(2, NOW), string.format("%d|100|5|1", NOW % HOUR), "a second legacy file migrates")

-- 1.2.0 run after 1.3.0 appends flat rows to the bucketed save: the buckets stay, the rows merge.
d.prices = {
    [hour] = { ["7"] = "0|70|5|1" },
    [boundary - HOUR] = { ["9"] = "0|90|5|1" },
    legacyRow(7, hour + 10, 60, 0),
    legacyRow(8, NOW, 80, 1),
    legacyRow(8, hour - HOUR, 85, 1),
    legacyRow(6, boundary - 1, 65, 1),
}
local mixed = d.prices
fire("PLAYER_LOGIN")
eq(d.prices, mixed, "a mixed save is migrated in place")
eq(price(7, hour), "0|70|5|1", "the existing bucket row is kept over a flat browse row")
eq(price(8, NOW), string.format("%d|80|5|1", NOW % HOUR), "a flat row joins an existing bucket")
eq(price(8, hour - HOUR), "0|85|5|1", "a flat row of a new hour makes its bucket")
eq(d.prices[boundary - HOUR], nil, "expired buckets and flat rows are dropped")
eq(d.prices[1], nil, "flat entries are removed")
eq(#d.prices, 0, "no flat entries left")
eq(priceCount(), 3, "buckets plus merged rows")
check(ns.priceStatus():find("3 scans", 1, true) ~= nil, "status counts merged rows")
fire("PLAYER_LOGIN")
eq(price(7, hour), "0|70|5|1", "a second login leaves the merged save alone")
d.prices = migrated
fire("PLAYER_LOGIN")

-- Further writes trim by the current clock, including a full scan timestamped before the cutoff.
T.now = hour + HOUR
ns.addPrice(5, T.now, 50, 5, 1)
eq(priceCount(), 2, "crossing an hour drops the entire newly expired bucket during play")
eq(d.prices[boundary], nil, "both sides of the former cutoff drop together")
ns.addPrice(3, boundary, 50, 5, 1)
eq(d.prices[boundary], nil, "a late scan cannot restore an expired hour")
ns.addPrice(2, NOW, 50, 5, 2)
eq(priceCount(), 2, "a rescan after trimming replaces the retained row")
eq(price(2, NOW), string.format("%d|50|5|2", NOW % HOUR), "rescan updates the retained row")

-- Logout expires old hours and keeps the cutoff hour.
T.now = hour + 14 * day
fire("PLAYER_LOGOUT")
eq(priceCount(), 2, "logout retains the cutoff hour")
T.now = T.now + HOUR
fire("PLAYER_LOGOUT")
eq(priceCount(), 1, "logout drops an expired hour")
eq(price(5, hour + HOUR), "0|50|5|1", "logout keeps the later hour")

-- Login also enforces the count cap. A bucketed save can have hours in any order.
ns.MAX_PRICES = 2
T.now = NOW
d.prices = {
    [hour] = { ["3"] = "0|30|5|1" },
    [hour - HOUR] = { ["1"] = "5|10|5|1", ["2"] = "8|20|5|1" },
    [boundary - HOUR] = { ["3"] = "3599|30|5|1" },
    [hour + HOUR] = { ["4"] = "0|40|5|1" },
}
local saved = d.prices
fire("PLAYER_LOGIN")
eq(d.prices, saved, "login counts a bucketed save in place")
eq(priceCount(), 2, "login trims to the cap")
eq(d.prices[boundary - HOUR], nil, "login drops expired buckets from a bucketed save")
eq(d.prices[hour - HOUR], nil, "login drops the oldest bucket in full")
eq(price(3, hour), "0|30|5|1", "login keeps the middle hour")
eq(price(4, hour + HOUR), "0|40|5|1", "login keeps the newest hour")
check(ns.priceStatus():find("2 scans", 1, true) ~= nil, "status counts the remaining rows after trim")

-- A full scan trims on its final chunk only.
d.prices = {}
ns.addPrices({ { 1, 1, 5, 1 }, { 2, 2, 5, 1 } }, hour - HOUR, true)
ns.addPrices({ { 3, 3, 5, 1 }, { 4, 4, 5, 1 } }, hour, true)
eq(priceCount(), 4, "no trim between chunks")
ns.addPrices({ { 5, 5, 5, 1 } }, hour + HOUR)
eq(priceCount(), 1, "the final chunk drops whole hours until under the cap")
eq(price(5, hour + HOUR), "0|5|5|1", "the final chunk keeps the newest hour")
ns.addPrice(5, hour + HOUR, 4, 5, 1)
eq(priceCount(), 1, "replacing a retained item does not add to the count")
eq(price(5, hour + HOUR), "0|4|5|1", "the retained row is replaced in place")
ns.addPrice(1, hour - HOUR, 9, 5, 1)
eq(priceCount(), 2, "a fresh write of an evicted item counts as a new row")
ns.addPrice(6, hour + HOUR, 6, 5, 1)
eq(priceCount(), 2, "crossing the cap evicts the older hour immediately")
eq(d.prices[hour - HOUR], nil, "the cap follows hour order even when an older hour is written later")
ns.addPrice(7, hour + HOUR, 7, 5, 1)
eq(priceCount(), 0, "a single bucket larger than the cap is dropped in full")
ns.MAX_PRICES = MAX_PRICES

-- Retail records no scans, but keeps the last price seen for the tooltip.
toc = 120105
d.prices = {}
d.ahSeen = {}
T.now = NOW + 3 * HOUR
listings[2770] = { { unitPrice = 140, quantity = 10 } }
fire("COMMODITY_SEARCH_RESULTS_UPDATED", 2770)
browse = { { itemKey = { itemID = 2771 }, minPrice = 910, totalQuantity = 4000 } }
fire("AUCTION_HOUSE_BROWSE_RESULTS_UPDATED")
eq(priceCount(), 0, "retail records no scans")
eq(d.ahSeen[2770], string.format("%d|140", NOW + 3 * HOUR), "retail keeps the searched price")
eq(d.ahSeen[2771], string.format("%d|910", NOW + 3 * HOUR), "and the browsed one")
ns.noteSeen(2770, NOW, 1)
eq(select(2, ns.lastSeen(2770)), 140, "an older sighting does not replace a newer one")

-- Last-seen prices: old ones dropped at login, the list capped.
local function seenCount()
    local n = 0
    for _ in pairs(d.ahSeen) do n = n + 1 end
    return n
end
d.ahSeen = { [1] = string.format("%d|5", NOW - 31 * 86400) }
ns.MAX_SEEN_ITEMS = 5
for i = 1, 5 do ns.noteSeen(100 + i, NOW + i, 50) end
T.now = NOW + 10
fire("PLAYER_LOGIN")
check(d.ahSeen[1] == nil, "a month-old price is dropped")
eq(seenCount(), 5, "at the cap every recent price is kept")
d.ahSeen[1] = string.format("%d|5", NOW - 31 * 86400)
ns.MAX_SEEN_ITEMS = 3
fire("PLAYER_LOGIN")
check(d.ahSeen[1] == nil, "a month-old price is dropped over the cap too")
check(d.ahSeen[105] and d.ahSeen[103] and not d.ahSeen[102], "the newest are kept")
eq(seenCount(), 3, "cut to the cap")
ns.MAX_SEEN_ITEMS = MAX_SEEN_ITEMS
check(ns.priceStatus():find("not used on Retail", 1, true) ~= nil, "status says so")

-- Full scan ----------------------------------------------------------------------------------

toc = 16001
d.prices, d.ahSeen, d.fullScanAt = {}, {}, nil
T.now = NOW + 5 * HOUR
local printed = {}
function print(s) printed[#printed + 1] = s end
local function last() return printed[#printed] or "" end
-- Chunks (delay 0) run at once; the timeout and browse debounce wait for a test to call them.
local timers = {}
C_Timer.After = function(delay, f)
    if delay == 0 then f() else timers[#timers + 1] = f end
end

-- Replicate rows (0-based): name, texture, count, ..., buyout 10th, ..., item id 17th.
local replicate = {}
local replicated = 0
local function auction(id, count, buyout)
    return { "n", "t", count, 1, true, 1, "", 0, 0, buyout, 0, nil, nil, nil, nil, 0, id, true }
end
C_AuctionHouse.ReplicateItems = function() replicated = replicated + 1 end
C_AuctionHouse.GetNumReplicateItems = function() return #replicate end
C_AuctionHouse.GetReplicateItemInfo = function(i) return unpack(replicate[i + 1]) end
C_AuctionHouse.MakeItemKey = function(id) return { itemID = id, uncached = id == 6000 or id == 6001, commodity = id ~= 5000 } end

check(frame.registered.REPLICATE_ITEM_LIST_UPDATE, "replicate event is listened to")
check(not ns.startFullScan(), "no scan with the auction house closed")
check(select(2, ns.startFullScan()):find("Open the auction house", 1, true), "and says why")

-- The button: built once on the auction house, its label follows the scan and the cooldown.
local eventFrame = frame
local btn = { enabled = true }
function btn:SetText(t) self.text = t end
function btn:Enable() self.enabled = true end
function btn:Disable() self.enabled = false end
function btn:SetSize() end
function btn:SetPoint() end
function btn:SetScript(name, f) self[name] = f end
local built = 0
function CreateFrame(kind)
    if kind == "Button" then built = built + 1; return btn end
    return eventFrame
end
AuctionHouseFrame = {}
fire("AUCTION_HOUSE_SHOW")
fire("AUCTION_HOUSE_SHOW")
eq(built, 1, "one button")
eq(btn.text, "Full scan", "ready label")
check(btn.enabled, "ready button is enabled")
eq(btn.OnUpdate, nil, "ready button has no countdown")
replicate = {
    auction(2770, 20, 3000),   -- 150 each
    auction(2770, 5, 700),     -- 140 each: the lowest
    auction(2770, 1, 0),       -- bid only: skipped
    auction(5000, 1, 99999),   -- gear by commodity status
    auction(6000, 3, 30),      -- uncached, trade goods class: kept
    auction(6001, 1, 50),      -- uncached weapon: skipped
}
ns.SCAN_CHUNK = 2
check(ns.startFullScan(), "a full scan starts")
eq(replicated, 1, "replicate asked once")
check(not ns.startFullScan(), "no second scan while one runs")
eq(btn.text, "Scanning...", "running label")
eq(btn.OnUpdate, nil, "a running scan waits for its result without polling")
fire("REPLICATE_ITEM_LIST_UPDATE")
eq(priceCount(), 2, "one row per commodity")
eq(price(2770, T.now), string.format("%d|140|25|2", T.now % HOUR), "lowest unit price, quantity and auctions with a buyout")
eq(price(6000, T.now), string.format("%d|10|3|1", T.now % HOUR), "an uncached commodity by its class")
eq(d.ahSeen[2770], string.format("%d|140", T.now), "the tooltip price too")
check(last():find("6 auctions, 2 commodities recorded (2 other items skipped)", 1, true), "summary: " .. last())
fire("REPLICATE_ITEM_LIST_UPDATE")
eq(priceCount(), 2, "a late update after the scan is ignored")

-- A full scan counts as a search of the hour: a browse or a partial search does not replace it.
browse = { { itemKey = { itemID = 2770 }, minPrice = 999, totalQuantity = 1 } }
fire("AUCTION_HOUSE_BROWSE_RESULTS_UPDATED")
table.remove(timers)()
partial[2770] = true
listings[2770] = { { unitPrice = 500, quantity = 1 } }
fire("COMMODITY_SEARCH_RESULTS_UPDATED", 2770)
partial[2770] = nil
eq(price(2770, T.now), string.format("%d|140|25|2", T.now % HOUR), "the full scan row is kept")

-- Browse and full scan classify an item the same way while its status is Unknown: a weapon with
-- item level 0 in its key is skipped by both, trade goods are recorded by both.
check(ns.isCommodity(6000) and not ns.isCommodity(6001), "the full scan's rule: trade goods yes, weapon no")
check(ns.isCommodity(6000, { itemID = 6000, uncached = true, itemLevel = 0 }), "same with a key: trade goods")
check(not ns.isCommodity(6001, { itemID = 6001, uncached = true, itemLevel = 0 }), "same with a key: weapon")
local scanNow = T.now
T.now = T.now + 2 * HOUR
browse = {
    { itemKey = { itemID = 6000, uncached = true, itemLevel = 0 }, minPrice = 10, totalQuantity = 3 },
    { itemKey = { itemID = 6001, uncached = true, itemLevel = 0 }, minPrice = 50, totalQuantity = 1 },
}
fire("AUCTION_HOUSE_BROWSE_RESULTS_UPDATED")
table.remove(timers)()
check(price(6000, T.now) and not price(6001, T.now), "a browse records the trade goods and skips the weapon, as the scan did")
T.now = scanNow

-- 15 minute cooldown.
T.now = T.now + 600
btn.OnUpdate(btn, 1)
eq(btn.text, "Scan in 5 min", "cooldown label")
check(not btn.enabled, "disabled while cooling down")
check(not ns.startFullScan(), "no scan within 15 minutes")
check(select(2, ns.startFullScan()):find("Next in 5 min", 1, true), "says how long")
T.now = T.now + 301
eq(ns.scanWait(), 0, "cooldown over")
btn.OnUpdate(btn, 1)
eq(btn.OnUpdate, nil, "the countdown stops when the cooldown expires")
check(btn.enabled, "countdown enables the button")

-- No answer: an empty list is reported, and so is closing the auction house.
replicate = {}
check(ns.startFullScan(), "scan again")
fire("REPLICATE_ITEM_LIST_UPDATE")
check(last():find("returned nothing", 1, true), "empty answer reported")
T.now = T.now + 901
check(ns.startFullScan(), "scan again")
timers[#timers]()
check(last():find("got no answer", 1, true), "no answer times out")
eq(select(2, ns.startFullScan()):sub(1, 30), "The server allows one full sca", "and still counts as a scan")
T.now = T.now + 901
check(ns.startFullScan(), "scan again")
fire("AUCTION_HOUSE_CLOSED")
check(last():find("auction house was closed", 1, true), "closing stops it")
timers[#timers]()
check(last():find("auction house was closed", 1, true), "the timeout does nothing after a stop")
T.now = T.now + 901
fire("AUCTION_HOUSE_SHOW")
local replicateOk = C_AuctionHouse.ReplicateItems
C_AuctionHouse.ReplicateItems = function() error("refused") end
local scannedAt = d.fullScanAt
local okScan, refused = ns.startFullScan()
check(not okScan and refused:find("refused", 1, true), "a refused scan says so")
eq(d.fullScanAt, scannedAt, "and starts no cooldown")
C_AuctionHouse.ReplicateItems = replicateOk
T.now = NOW + 7 * HOUR

-- Legacy API (Classic Era): QueryAuctionItems getAll and GetAuctionItemInfo("list", i).
local modernAH = C_AuctionHouse
C_AuctionHouse = nil
local list = { auction(2589, 20, 2000), false, auction(2589, 10, 900) }
for _ = 1, 49 do list[#list + 1] = auction(2589, 1, 0) end -- bid only: skipped; 52 rows, past one browse page
local queried
local batch, total
function CanSendAuctionQuery() return true, queried == nil end
function QueryAuctionItems(_, _, _, _, _, _, all) queried = all end
function GetNumAuctionItems() return batch or #list, total or #list end
function GetAuctionItemInfo(_, i) return unpack(assert(list[i])) end
fire("AUCTION_HOUSE_SHOW")
fire("AUCTION_ITEM_LIST_UPDATE")
eq(priceCount(), 3, "a list update with no scan running records nothing")
check(pcall(fire, "REPLICATE_ITEM_LIST_UPDATE"), "a replicate event without C_AuctionHouse is ignored")
check(ns.startFullScan(), "legacy full scan starts")
eq(queried, true, "asks for everything")
batch, total = 50, 50
fire("AUCTION_ITEM_LIST_UPDATE")
eq(priceCount(), 3, "a browse page (50 of 50) is not the full scan")
check(select(2, ns.startFullScan()):find("already running", 1, true), "and the scan keeps waiting")
batch, total = 52, 120
fire("AUCTION_ITEM_LIST_UPDATE")
eq(priceCount(), 3, "a partial list (batch below total) is ignored")
check(select(2, ns.startFullScan()):find("already running", 1, true), "still waiting")
batch, total = nil, nil
fire("AUCTION_ITEM_LIST_UPDATE")
eq(price(2589, T.now), string.format("%d|90|30|2", T.now % HOUR), "legacy rows recorded")
T.now = T.now + 2000
d.fullScanAt = nil
check(not ns.startFullScan(), "the server's getAll throttle is respected")
QueryAuctionItems, GetNumAuctionItems, GetAuctionItemInfo, CanSendAuctionQuery = nil, nil, nil, nil
AuctionHouseFrame = nil
C_AuctionHouse = modernAH
fire("AUCTION_HOUSE_CLOSED")

-- Read once per row, resume past errors, and spread commodity writes over frames.
d.prices, d.ahSeen, d.fullScanAt = {}, {}, nil
local pending = {}
C_Timer.After = function(delay, f)
    if delay == 0 then pending[#pending + 1] = f end
end
local calls, protectedReads = 0, 0
local realPcall = pcall
ns.SCAN_CHUNK = 150
C_AuctionHouse.GetNumReplicateItems = function() return 302 end
C_AuctionHouse.GetReplicateItemInfo = function(i)
    calls = calls + 1
    if i == 80 then error("broken replicate row") end
    return unpack(auction(10000 + i, 2, 100))
end
fire("AUCTION_HOUSE_SHOW")
check(ns.startFullScan(), "large scan starts")
pcall = function(...)
    protectedReads = protectedReads + 1
    return realPcall(...)
end
fire("REPLICATE_ITEM_LIST_UPDATE")
eq(calls, 150, "first frame reads one chunk")
while calls < 302 do table.remove(pending, 1)() end
pcall = realPcall
eq(calls, 302, "a failed row is skipped without replaying its neighbors")
check(protectedReads < 10, "row reads are protected by chunk")
eq(priceCount(), 0, "classification and storage wait for the next frame")
ns.addPrice(10000, T.now + 1, 75, 1, 1)
ns.noteSeen(10000, T.now + 1, 75)
table.remove(pending, 1)()
local partialCount = priceCount()
check(partialCount > 1 and partialCount < 301, "storage yields between batches of items")
fire("AUCTION_HOUSE_CLOSED")
while #pending > 0 do table.remove(pending, 1)() end
eq(priceCount(), 301, "all good rows stored even after closing the auction house")
eq(price(10000, T.now + 1), string.format("%d|75|1|1", (T.now + 1) % HOUR), "a later search survives a pending scan write")
eq(select(2, ns.lastSeen(10000)), 75, "a later tooltip sighting survives as well")
eq(btn.OnUpdate, nil, "no cooldown polling while closed")
fire("AUCTION_HOUSE_SHOW")
check(btn.OnUpdate ~= nil, "reopening during cooldown restarts the countdown")
fire("AUCTION_HOUSE_CLOSED")

-- Closing mid-read: the scan goes on only while the replicate rows are still there.
d.prices, d.ahSeen, d.fullScanAt = {}, {}, nil
pending = {}
local rows = 302
C_AuctionHouse.GetNumReplicateItems = function() return rows end
C_AuctionHouse.GetReplicateItemInfo = function(i) return unpack(auction(20000 + i, 2, 100)) end
fire("AUCTION_HOUSE_SHOW")
check(ns.startFullScan(), "scan before a close")
fire("REPLICATE_ITEM_LIST_UPDATE")
fire("AUCTION_HOUSE_CLOSED")
rows = 0
while #pending > 0 do table.remove(pending, 1)() end
eq(priceCount(), 0, "rows cleared by the close: nothing recorded")
check(last():find("closed before it was read", 1, true), "and says so: " .. last())
check(d.fullScanAt ~= nil, "the cooldown stays spent")
rows = 302
d.fullScanAt = nil
fire("AUCTION_HOUSE_SHOW")
check(ns.startFullScan(), "scan again")
fire("REPLICATE_ITEM_LIST_UPDATE")
fire("AUCTION_HOUSE_CLOSED")
while #pending > 0 do table.remove(pending, 1)() end
eq(priceCount(), 302, "rows still there after the close: the scan finishes")
check(last():find("302 auctions", 1, true), "with its summary: " .. last())

-- An error inside a scan step ends the scan; a new one can start.
local function failedScan(label)
    pending = {}
    d.fullScanAt = nil
    fire("AUCTION_HOUSE_SHOW")
    check(ns.startFullScan(), label .. ": starts")
    fire("REPLICATE_ITEM_LIST_UPDATE")
    while #pending > 0 do table.remove(pending, 1)() end
    check(last():find("Full scan failed: ", 1, true) and last():find("try again later", 1, true), label .. ": says so: " .. last())
    eq(btn.text, "Scan in 15 min", label .. ": the button leaves Scanning...")
    local said = #printed
    fire("REPLICATE_ITEM_LIST_UPDATE")
    eq(#printed, said, label .. ": a late update after the failure does nothing")
    fire("AUCTION_HOUSE_CLOSED")
end
local addPricesOk = ns.addPrices
ns.addPrices = function() error("store boom") end
failedScan("store error")
check(last():find("store boom", 1, true), "the error is shown")
ns.addPrices = addPricesOk
local isCommodityOk = ns.isCommodity
ns.isCommodity = function() error("class boom") end
failedScan("classify error")
ns.isCommodity = isCommodityOk
ns.SCAN_CHUNK = nil -- breaks readModern inside the event handler
failedScan("read error")
ns.SCAN_CHUNK = 150
d.prices, d.fullScanAt = {}, nil
pending = {}
fire("AUCTION_HOUSE_SHOW")
check(ns.startFullScan(), "a scan after failures starts")
fire("REPLICATE_ITEM_LIST_UPDATE")
while #pending > 0 do table.remove(pending, 1)() end
eq(priceCount(), 302, "and finishes")
check(last():find("302 auctions", 1, true), "with its summary: " .. last())
fire("AUCTION_HOUSE_CLOSED")

-- Retail does not scan.
toc = 120105
fire("AUCTION_HOUSE_SHOW")
local ok, why = ns.startFullScan()
check(not ok and why:find("Retail", 1, true), "retail refuses a full scan")
fire("AUCTION_HOUSE_CLOSED")
print = T.print
T.stubClock()
ns.SCAN_CHUNK = 5000
d.prices = {}

-- A client without the auction house API loads and ignores the events.
toc = 16001
C_AuctionHouse = nil
fire("COMMODITY_SEARCH_RESULTS_UPDATED", 2770)
fire("AUCTION_HOUSE_BROWSE_RESULTS_UPDATED")
eq(priceCount(), 0, "no API, no error")

T.done()
