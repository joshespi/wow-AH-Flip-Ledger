-- Drives the auction house (Alliance, Horde, neutral) tracking under Lua 5.1 with stubbed WoW APIs,
-- as a Forever client and as Retail. What the real client answers is unverified; see readHouse in
-- Core.lua. Writes the session as saved variables when given a path. Run with addon/tests/run.sh.
local ADDON_DIR = assert(arg[1], "usage: lua houses.lua <addon dir> [saved variables out]")
local OUT = arg[2]

local T = dofile((arg[0]:match("^(.*)[/\\]") or ".") .. "/harness.lua")
local check, eq = T.check, T.eq

T.stubClock()
T.stubCoins()
local NOW, HOUR, DAY = T.now, 3600, 86400
local START = NOW - NOW % HOUR
local toc, realm = 16001, "Realm"
function GetBuildInfo() return "1.60.1", "70790", "Nov 4 2026", toc end
function GetNormalizedRealmName() return realm end
function GetTime() return 1 end
UnitGUID = function() return "Player-1-0A1B2C3D" end

local timers
C_Timer.After = function(delay, f)
    if timers then timers[#timers + 1] = f elseif delay < 60 then f() end
end
local function runTimers()
    while #timers > 0 do table.remove(timers, 1)() end
end

local _, fire = T.stubFrames()
T.stubHooks()

local CLOTH, HERB, ORE = 2589, 2447, 2770
local NAMES = { [CLOTH] = "Linen Cloth", [HERB] = "Peacebloom", [ORE] = "Copper Ore" }
C_Item = {
    GetItemID = function(loc) return loc.id end,
    GetItemNameByID = function(id) return NAMES[id] end,
    GetItemInfoInstant = function(id)
        if type(id) == "number" then return id, "", "", "", 0, 7 end
    end,
}

local faction, map
function UnitFactionGroup(unit)
    if unit == "npc" then return faction, faction end
end
C_Map = { GetBestMapForUnit = function() return map end }

local listings, browse, replicate = {}, {}, {}
C_AuctionHouse = {
    StartCommoditiesPurchase = function() end,
    ConfirmCommoditiesPurchase = function() end,
    PostCommodity = function() end,
    CalculateCommodityDeposit = function(_, _, qty) return qty * 10 end,
    GetNumCommoditySearchResults = function(id) return #(listings[id] or {}) end,
    GetCommoditySearchResultInfo = function(id, i) return (listings[id] or {})[i] end,
    GetBrowseResults = function() return browse end,
    ReplicateItems = function() end,
    GetNumReplicateItems = function() return #replicate end,
    GetReplicateItemInfo = function(i)
        local r = replicate[i + 1]
        return "n", "t", r.count, 1, true, 1, "", 0, 0, r.buyout, 0, nil, nil, nil, nil, 0, r.id
    end,
}

local mail = {}
AUCTION_EXPIRED_MAIL_SUBJECT = "Auction expired: %s"
AUCTION_REMOVED_MAIL_SUBJECT = "Auction cancelled: %s"
function GetInboxNumItems() return #mail end
function GetInboxHeaderInfo(i)
    local m = mail[i]
    return nil, nil, m.sender, m.subject, 0, 0, 29, m.item ~= nil
end
function GetInboxInvoiceInfo(i)
    local inv = mail[i].invoice
    if inv then return "seller", inv.name, nil, inv.gross, 0, 0, inv.cut, 0, 0, 0, inv.qty end
end
function GetInboxItem(i, j)
    local it = j == 1 and mail[i].item
    if it then return NAMES[it.id], it.id, nil, it.qty end
end
function TakeInboxMoney() end
function TakeInboxItem() end

local ns = T.load(ADDON_DIR, { "Core.lua", "Recorder.lua", "Prices.lua", "Scan.lua", "Inventory.lua" })

-- An old save: nothing in it changes at login --------------------------------------------------

local oldEvents = {
    string.format("buy|%d|Realm|%d|20|2000", NOW - DAY, CLOTH),
    string.format("sale|%d|Realm|%d|10|3000|150", NOW - DAY, CLOTH),
    string.format("expired|%d|Realm|%d|5", NOW - DAY, CLOTH),
    string.format("deposit|%d|Realm|%d|5|50", NOW - DAY, CLOTH),
}
local oldLot = string.format("%d|%d|5|50|Realm", CLOTH, NOW - DAY)
local oldSeen = string.format("%d|95", NOW - DAY)
WowFlipLedgerDB = {
    events = { unpack(oldEvents) },
    unresolved = { string.format("sale|%d|Realm|Mystery|1|500|25", NOW - DAY) },
    lots = { oldLot },
    ahSeen = { [CLOTH] = oldSeen },
    prices = { [START - DAY] = { [tostring(CLOTH)] = "5|95|100|3" } },
    realm = "Realm",
    realmRepaired = true,
}
fire("PLAYER_LOGIN")
local d = ns.db()
for i, row in ipairs(oldEvents) do eq(d.events[i], row, "old record " .. i .. " is unchanged") end
eq(#d.events, 4, "none added")
eq(d.unresolved[1], string.format("sale|%d|Realm|Mystery|1|500|25", NOW - DAY), "old waiting sale unchanged")
eq(d.lots[1], oldLot, "old lot unchanged")
eq(d.ahSeen[CLOTH], oldSeen, "old sighting unchanged")
eq(d.prices[START - DAY][tostring(CLOTH)], "5|95|100|3", "old price hour unchanged")
eq(d.markets, nil, "no market is invented for it")
local L = ns.decoded(d.events)
for i = 1, 4 do eq(L.house[i], "", "old record " .. i .. " has no known house") end
local seen = ns.seenByHouse(CLOTH)
check(#seen == 1 and seen[1].t == NOW - DAY and seen[1].lowest == 95 and seen[1].house == "", "the old sighting reads as an unknown house")
eq(ns.tooltipLines(CLOTH)[1][1], "AH seen", "and its tooltip line looks as before")

-- ns.house() -----------------------------------------------------------------------------------

local function open(f, m)
    faction, map = f, m
    fire("AUCTION_HOUSE_SHOW")
end
local function close() fire("AUCTION_HOUSE_CLOSED") end

eq(ns.house(), "", "no auction house open")
open("Alliance")
eq(ns.house(), "a", "Alliance")
close()
eq(ns.house(), "", "closing forgets it")
open("Horde")
eq(ns.house(), "h", "Horde")
open(nil)
eq(ns.house(), "", "no faction is an unknown house")
open(nil, 1434)
eq(ns.house(), "n", "but a goblin town needs none")
open("Neutral")
eq(ns.house(), "n", "Neutral")
open("Something")
eq(ns.house(), "", "an answer we do not know is no house")
for _, zone in ipairs({ 1434, 1446, 1452, 210, 71, 83 }) do
    open("Alliance", zone)
    eq(ns.house(), "n", "goblin town zone " .. zone .. " wins over the faction")
end
open("Horde", 1454)
eq(ns.house(), "h", "another map does not")
local mapApi, factionApi = C_Map, UnitFactionGroup
C_Map = nil
open("Horde")
eq(ns.house(), "h", "no map API")
C_Map, UnitFactionGroup = {}, nil
open("Horde")
eq(ns.house(), "", "no faction API: unknown, not neutral")
C_Map, UnitFactionGroup = mapApi, factionApi

local during
ns.on("AUCTION_HOUSE_SHOW", function() during = ns.house() end)
open("Alliance")
eq(during, "a", "later handlers of the event see the new house")
close()

-- Buys -------------------------------------------------------------------------------------------

local function newest(n) return d.events[#d.events - (n or 0)] end
local function start(id, qty, total)
    C_AuctionHouse.StartCommoditiesPurchase(id, qty)
    fire("COMMODITY_PRICE_UPDATED", 1, total)
    C_AuctionHouse.ConfirmCommoditiesPurchase(id, qty)
end
for _, h in ipairs({ { "Alliance", "a" }, { "Horde", "h" }, { "Neutral", "n" } }) do
    open(h[1])
    start(HERB, 5, 500)
    fire("COMMODITY_PURCHASE_SUCCEEDED")
    eq(newest(), string.format("buy|%d|Realm|%d|5|500|%s", NOW, HERB, h[2]), "a buy at " .. h[1])
end
start(HERB, 6, 600)
close()
open("Horde")
fire("COMMODITY_PURCHASE_SUCCEEDED")
eq(newest(), string.format("buy|%d|Realm|%d|6|600|n", NOW, HERB), "a buy confirmed later keeps the house it started at")
close()

-- Mail -------------------------------------------------------------------------------------------

local T0 = NOW - DAY -- the mail's date (29 days left)
local function sale(sender, name, qty)
    mail = {}
    fire("MAIL_INBOX_UPDATE")
    mail = { { sender = sender, subject = "Auction successful", invoice = { name = name, gross = 100 * qty, cut = 5 * qty, qty = qty } } }
    TakeInboxMoney(1)
end
local function back(sender, subject, id, qty)
    mail = {}
    fire("MAIL_INBOX_UPDATE")
    mail = { { sender = sender, subject = subject, item = { id = id, qty = qty } } }
    TakeInboxItem(1, 1)
end
local function post(at, id, qty)
    open(at)
    C_AuctionHouse.PostCommodity({ id = id }, 2, qty, 100)
    fire("AUCTION_HOUSE_AUCTION_CREATED", 1)
    close()
end
local function saleRow(id, qty, house)
    return string.format("sale|%d|Realm|%d|%d|%d|%d", T0, id, qty, 100 * qty, 5 * qty) .. (house and "|" .. house or "")
end
ns.learn(CLOTH)
ns.learn(HERB)
d.lots = {}

for _, m in ipairs({ { "Alliance Auction House", "a" }, { "Horde Auction House", "h" }, { "Blackwater Auction House", "n" } }) do
    local sender, h = m[1], m[2]
    sale(sender, "Linen Cloth", 2)
    eq(newest(), saleRow(CLOTH, 2, h), "a sale mailed by " .. sender)
    back(sender, "Auction expired: Linen Cloth", CLOTH, 3)
    eq(newest(), string.format("expired|%d|Realm|%d|3|%s", T0, CLOTH, h), "an expiry")
    back(sender, "Auction cancelled: Linen Cloth", CLOTH, 4)
    eq(newest(), string.format("cancelled|%d|Realm|%d|4|%s", T0, CLOTH, h), "a cancel")
end

-- Another sender: the house of the lots the mail used.
sale("Auktionshaus", "Linen Cloth", 2)
eq(newest(), saleRow(CLOTH, 2), "no sender we know and no lot: the field is left out")

post("Horde", CLOTH, 10)
eq(d.lots[1], string.format("%d|%d|10|100|Realm|h", CLOTH, NOW), "a lot carries its house")
sale("Auktionshaus", "Linen Cloth", 4)
eq(newest(), saleRow(CLOTH, 4, "h"), "a sale falls back to its lot's house")
eq(d.lots[1], string.format("%d|%d|6|60|Realm|h", CLOTH, NOW), "what is left of the lot keeps it")
TakeInboxMoney(1)
eq(d.lots[1], string.format("%d|%d|6|60|Realm|h", CLOTH, NOW), "the same mail again uses no lot")
eq(newest(), saleRow(CLOTH, 4, "h"), "and books nothing")
back("Auktionshaus", "Auction expired: Linen Cloth", CLOTH, 6)
eq(newest(1), string.format("expired|%d|Realm|%d|6|h", T0, CLOTH), "so does an expiry")
eq(newest(), string.format("deposit|%d|Realm|%d|6|60|h", T0, CLOTH), "and its lost deposit, written after it")
eq(#d.lots, 0, "the lot is used up")

post("Alliance", CLOTH, 5)
post("Horde", CLOTH, 5)
sale("Auktionshaus", "Linen Cloth", 8)
eq(newest(), saleRow(CLOTH, 8), "lots of two houses give no house")
eq(d.lots[1], string.format("%d|%d|2|20|Realm|h", CLOTH, NOW), "but are used up")

d.lots = {}
post("Alliance", CLOTH, 5)
post("Horde", CLOTH, 5)
sale("Auktionshaus", "Linen Cloth", 3)
eq(newest(), saleRow(CLOTH, 3), "with lots open in two houses the older one is not guessed")

d.lots = {}
ns.addLot(CLOTH, NOW, 5, 50, "Realm")
post("Alliance", CLOTH, 5)
sale("Auktionshaus", "Linen Cloth", 10)
eq(newest(), saleRow(CLOTH, 10), "a lot of an unknown house gives none either")

post("Alliance", CLOTH, 5)
back("Horde Auction House", "Auction cancelled: Linen Cloth", CLOTH, 5)
eq(newest(), string.format("cancelled|%d|Realm|%d|5|h", T0, CLOTH), "a mail of another house loses no deposit of this one")
eq(#d.lots, 1, "its lot stays open")
back("Alliance Auction House", "Auction cancelled: Linen Cloth", CLOTH, 5)
eq(newest(), string.format("deposit|%d|Realm|%d|5|50|a", T0, CLOTH), "its own house's mail does")
ns.addLot(CLOTH, NOW, 5, 50, "Realm")
back("Horde Auction House", "Auction cancelled: Linen Cloth", CLOTH, 5)
eq(newest(), string.format("deposit|%d|Realm|%d|5|50|h", T0, CLOTH), "a lot of an unknown house matches any, and the mail names it")
eq(select(3, ns.takeLots(CLOTH, 1, "Realm", "")), "", "no lot, no house")
eq(select(3, ns.takeLots(CLOTH, 1, "Realm", "a")), "a", "a known house stays without a lot")

-- The queues keep the house ----------------------------------------------------------------------

sale("Horde Auction House", "Copper Ore", 2)
local waiting = d.unresolved[#d.unresolved]
eq(waiting, string.format("sale|%d|Realm|Copper Ore|2|200|10|h", T0), "a waiting sale carries it last")
sale("Auktionshaus", "Copper Ore", 3)
eq(d.unresolved[#d.unresolved], string.format("sale|%d|Realm|Copper Ore|3|300|15", T0), "or not at all")
post("Alliance", ORE, 3)
ns.learn(ORE)
ns.resolveWaiting()
eq(newest(1), saleRow(ORE, 2, "h"), "released with the sender's house")
eq(newest(), saleRow(ORE, 3, "a"), "or its lot's")
eq(#d.unresolved, 1, "the old waiting sale still waits")

realm, d.charRealms = "", {}
open("Neutral")
start(HERB, 7, 700)
fire("COMMODITY_PURCHASE_SUCCEEDED")
C_AuctionHouse.PostCommodity({ id = HERB }, 2, 9, 100)
fire("AUCTION_HOUSE_AUCTION_CREATED", 1)
listings[ORE] = { { unitPrice = 77, quantity = 1 } }
fire("COMMODITY_SEARCH_RESULTS_UPDATED", ORE)
check(d.prices[START] and d.prices[START][tostring(ORE)], "a price with no known realm goes to the unknown market")
close()
sale("Horde Auction House", "Linen Cloth", 1)
back("Alliance Auction House", "Auction expired: Linen Cloth", CLOTH, 1)
eq(#d.pendingRealm, 4, "all four wait for a realm")
realm = "Realm"
fire("PLAYER_ENTERING_WORLD")
eq(newest(2), string.format("buy|%d|Realm|%d|7|700|n", NOW, HERB), "a held buy keeps its house")
eq(newest(1), saleRow(CLOTH, 1, "h"), "a held sale")
eq(newest(), string.format("expired|%d|Realm|%d|1|a", T0, CLOTH), "a held expiry")
eq(d.lots[#d.lots], string.format("%d|%d|9|90|Realm|n", HERB, NOW), "a held lot")

-- Reading the log --------------------------------------------------------------------------------

L = ns.decoded(d.events)
local byKind = {}
for i = 1, L.n do
    local tail = d.events[i]:match("|([ahn])$") or ""
    if L.house[i] ~= tail then byKind[#byKind + 1] = d.events[i] end
end
eq(#byKind, 0, "every kind's house is read from its own field: " .. tostring(byKind[1]))
local one = ns.decoded({ "sale|1|R|5|2|300|15|h", "expired|1|R|5|2|x", "buy|1|R|5|2|300" })
check(one.a[1] == 300 and one.b[1] == 15 and one.house[1] == "h", "a sale's amounts are where they were")
check(one.house[2] == "" and one.house[3] == "", "an unknown code or no field is no house")
local plain, _, plainDelta = ns.merge({ positions = {} }, { "buy|1|R|5|4|400", "sale|2|R|5|2|300|15" })
local tagged, _, taggedDelta = ns.merge({ positions = {} }, { "buy|1|R|5|4|400|a", "sale|2|R|5|2|300|15|h" })
check(plain[1].held == tagged[1].held and plain[1].cost == tagged[1].cost and plainDelta.realized == taggedDelta.realized, "the merge does not depend on houses")

-- Prices per market --------------------------------------------------------------------------------

d.prices, d.ahSeen, d.markets = {}, {}, nil
local function price(market, id, hour)
    local bucket = d.prices[market and ((hour or START) .. "|" .. market) or (hour or START)]
    return bucket and bucket[tostring(id)]
end
local OFF = NOW % HOUR
local function search(id, low, qty)
    listings[id] = { { unitPrice = low, quantity = qty } }
    fire("COMMODITY_SEARCH_RESULTS_UPDATED", id)
end

open("Alliance")
search(CLOTH, 100, 10)
close()
open("Horde")
search(CLOTH, 200, 20)
browse = { { itemKey = { itemID = HERB }, minPrice = 33, totalQuantity = 44 }, { itemKey = { itemID = CLOTH }, minPrice = 1, totalQuantity = 1 } }
fire("AUCTION_HOUSE_BROWSE_RESULTS_UPDATED")
close()
eq(table.concat(d.markets, ","), "Realm|a,Realm|h", "markets in the order seen")
eq(price(1, CLOTH), OFF .. "|100|10|1", "one market's hour")
eq(price(2, CLOTH), OFF .. "|200|20|1", "the other's, side by side; its search is kept over a browse")
eq(price(2, HERB), OFF .. "|33|44|0", "a browse row")
eq(price(nil, CLOTH), nil, "nothing in the unknown market")
open("Alliance")
browse = { { itemKey = { itemID = CLOTH }, minPrice = 90, totalQuantity = 5 }, { itemKey = { itemID = HERB }, minPrice = 30, totalQuantity = 5 } }
timers = {}
fire("AUCTION_HOUSE_BROWSE_RESULTS_UPDATED")
close()
runTimers()
timers = nil
eq(price(1, HERB), OFF .. "|30|5|0", "a browse read after closing keeps its house")
eq(price(1, CLOTH), OFF .. "|100|10|1", "the search still wins in its own market")
search(ORE, 60, 6)
eq(price(1, ORE), OFF .. "|60|6|1", "a search answered after closing belongs to the house just closed")
eq(#d.markets, 2, "a known market is not added twice")

-- Seen prices, per house.
eq(d.ahSeen[CLOTH], string.format("%d|90|a;%d|1|h", NOW, NOW), "newest per house, joined")
T.now = NOW + 60
open("Horde")
search(CLOTH, 210, 20)
close()
eq(d.ahSeen[CLOTH], string.format("%d|90|a;%d|210|h", NOW, NOW + 60), "a new sighting replaces its own house's only")
ns.noteSeen(CLOTH, NOW - 5, 1, nil, "a")
ns.noteSeen(CLOTH, NOW - 5, 80)
eq(d.ahSeen[CLOTH], string.format("%d|90|a;%d|210|h;%d|80", NOW, NOW + 60, NOW - 5), "an older sighting loses in its own house only")
local lines = {}
for _, l in ipairs(ns.tooltipLines(CLOTH)) do
    if l[1]:find("^AH seen") then lines[#lines + 1] = l[1] .. "=" .. l[2] end
end
eq(table.concat(lines, "; "), "AH seen (Alliance)=0g00s90c (just now); AH seen (Horde)=0g02s10c (just now); AH seen=0g00s80c (just now)", "a tooltip line per house")
d.ahSeen[1] = string.format("%d|5|a;%d|6|h", NOW - 31 * DAY, NOW)
d.ahSeen[2] = string.format("%d|5|a;%d|6", NOW - 31 * DAY, NOW - 32 * DAY)
fire("PLAYER_LOGIN")
eq(d.ahSeen[1], NOW .. "|6|h", "login drops one house's month-old price")
eq(d.ahSeen[2], nil, "and an item with nothing newer")
local maxSeen = ns.MAX_SEEN_ITEMS
ns.MAX_SEEN_ITEMS = 1
d.ahSeen = { [1] = string.format("%d|5|a;%d|6|h", NOW - 9, NOW), [2] = (NOW - 5) .. "|5|a" }
fire("PLAYER_LOGIN")
check(d.ahSeen[1] and not d.ahSeen[2], "the cap keeps items by their newest sighting")
ns.MAX_SEEN_ITEMS = maxSeen
d.ahSeen = {}
T.now = NOW

-- The caps count every market; age drops a market's hours too.
local kept, maxPrices = d.prices, ns.MAX_PRICES
d.prices = {
    [START - HOUR .. "|2"] = { ["1"] = "0|1|1|1" },
    [START .. "|1"] = { ["1"] = "0|1|1|1" },
    [START .. "|2"] = { ["1"] = "0|1|1|1" },
    [START] = { ["1"] = "0|1|1|1" },
    [START - 15 * DAY .. "|1"] = { ["1"] = "0|1|1|1" },
    junk = { ["1"] = "0|1|1|1" },
    string.format("%d|7|70|5|1", NOW),
}
fire("PLAYER_LOGIN")
check(not d.prices[START - 15 * DAY .. "|1"] and not d.prices.junk, "login drops old and unreadable keys")
check(d.prices[START - HOUR .. "|2"] and d.prices[START .. "|1"] and d.prices[START .. "|2"], "and keeps the markets")
eq(price(nil, 7), OFF .. "|70|5|1", "a flat row joins the unknown market")
check(ns.priceStatus():find("5 scans", 1, true) ~= nil, "status counts all markets: " .. ns.priceStatus())
ns.MAX_PRICES = 4
fire("PLAYER_LOGIN")
check(not d.prices[START - HOUR .. "|2"] and d.prices[START .. "|1"] and d.prices[START .. "|2"] and d.prices[START], "the cap drops the oldest hour of any market")
ns.MAX_PRICES = maxPrices
d.prices = kept

-- Full scan: the market it started in, though the auction house closed and another opened.
T.now = START + HOUR
replicate = { { id = CLOTH, count = 10, buyout = 1500 }, { id = HERB, count = 5, buyout = 100 }, { id = CLOTH, count = 1, buyout = 160 } }
ns.SCAN_CHUNK = 1
timers = {}
open("Horde")
check(ns.startFullScan(), "a full scan starts")
fire("REPLICATE_ITEM_LIST_UPDATE")
close()
open("Alliance")
local say = print
print = function() end
runTimers()
print = say
timers = nil
eq(price(2, CLOTH, START + HOUR), "0|150|11|2", "the scan is stored where it started")
eq(price(1, CLOTH, START + HOUR), nil, "not where it ended")
check(d.ahSeen[HERB]:find("|20|h", 1, true) ~= nil, "nor its sightings: " .. d.ahSeen[HERB])
search(CLOTH, 105, 12)
eq(price(1, CLOTH, START + HOUR), "0|105|12|1", "and the other house can be searched in that hour")
close()

-- Status -------------------------------------------------------------------------------------------

local n = { a = 0, h = 0, n = 0, [""] = 0 }
for _, e in ipairs(d.events) do
    local h = e:match("|([ahn])$") or ""
    n[h] = n[h] + 1
end
local counts = string.format("Records by house: Alliance %d, Horde %d, Neutral %d, Unknown %d.", n.a, n.h, n.n, n[""])
open("Horde")
check(ns.recorderStatus():find("Auction house now: Horde. " .. counts, 1, true) ~= nil, "status: house and counts: " .. ns.recorderStatus())
close()
check(ns.recorderStatus():find("Auction house now: none or unknown.", 1, true) ~= nil, "none open")

-- The sample: also an hour of the unknown market, from before houses were tracked.
ns.addPrice(CLOTH, START, 98, 40, 2)
fire("PLAYER_LOGOUT")
if OUT then
    T.now = NOW
    T.writeSaved(OUT, d)
end

-- Retail: one market, the old formats ----------------------------------------------------------------

toc = 120105
WowFlipLedgerDB = nil
fire("PLAYER_LOGIN")
d = ns.db()
T.now = NOW
open("Alliance", 71)
eq(ns.house(), "", "retail has no houses")
start(HERB, 5, 500)
fire("COMMODITY_PURCHASE_SUCCEEDED")
eq(newest(), string.format("buy|%d|Realm|%d|5|500", NOW, HERB), "retail buy as before")
search(HERB, 9, 9)
eq(d.ahSeen[HERB], NOW .. "|9", "retail sighting as before")
check(d.prices == nil and d.markets == nil, "no prices, no markets")
post("Alliance", HERB, 5)
eq(d.lots[1], string.format("%d|%d|5|50|Realm", HERB, NOW), "retail lot as before")
back("Alliance Auction House", "Auction expired: Peacebloom", HERB, 5)
eq(newest(1), string.format("expired|%d|Realm|%d|5", T0, HERB), "retail ignores the sender")
eq(newest(), string.format("deposit|%d|Realm|%d|5|50", T0, HERB), "retail deposit as before")
check(not ns.recorderStatus():find("house now", 1, true), "retail status has no houses")

T.done()
