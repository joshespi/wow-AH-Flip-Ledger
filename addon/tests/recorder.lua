-- Loads Recorder.lua and Inventory.lua under Lua 5.1 with stubbed WoW APIs and drives them the way
-- the game would: purchase events, mailbox hooks, container scans. It checks the logic and the
-- records written; it cannot show what the real client sends. Run with addon/tests/run.sh.
local ADDON_DIR = assert(arg[1], "usage: lua recorder.lua <addon dir>")

local T = dofile((arg[0]:match("^(.*)[/\]") or ".") .. "/harness.lua")
local check, eq = T.check, T.eq

-- Stubs ---------------------------------------------------------------------------------------

T.stubClock()
local NOW = T.now
local DAY = 86400
function GetTime() return 123.456 end
function GetNormalizedRealmName() return "Area52" end
local playerMoney = 0
function GetMoney() return playerMoney end
function GetBuildInfo() return "12.1.5", "70783", "Nov 1 2026", 120105 end
WOW_PROJECT_ID = 1
UnitGUID = function() return "Player-3676-0A1B2C3D" end
C_Item = {
    GetItemID = function(loc) return loc.id end,
    GetItemNameByID = function(id) return ({ [238371] = "Wyrmfish", [238365] = "Swarmer", [238366] = "Swarmer" })[id] end,
    GetItemInfoInstant = function(name) return ({ ["Cached Thing"] = 4242 })[name] end,
}

local frame, fire = T.stubFrames()
T.stubHooks()

-- Auction house
local results = {}
C_AuctionHouse = {
    StartCommoditiesPurchase = function() end,
    ConfirmCommoditiesPurchase = function() end,
    PostCommodity = function() end,
    CalculateCommodityDeposit = function(_, duration, qty) return qty * 10 * duration end,
    GetCommoditySearchResultsQuantity = function() return #results end,
    GetCommoditySearchResultInfo = function(_, i) return results[i] end,
    GetOwnedAuctions = function()
        return {
            { itemKey = { itemID = 238371 }, quantity = 50, status = 0 },
            { itemKey = { itemID = 238371 }, quantity = 25, status = 0 },
            { itemKey = { itemID = 238365 }, quantity = 99, status = 1 },
        }
    end,
}

-- Mailbox
local mail = {}
AUCTION_EXPIRED_MAIL_SUBJECT = "Auction expired: %s"
AUCTION_REMOVED_MAIL_SUBJECT = "Auction cancelled: %s"
ATTACHMENTS_MAX_RECEIVE = 16
function GetInboxNumItems() return #mail end
function GetInboxHeaderInfo(i)
    local m = mail[i]
    return nil, nil, "Auction House", m.subject, m.money or 0, 0, m.daysLeft or 29.5, m.items ~= nil
end
function GetInboxText() end
function GetInboxInvoiceInfo(i)
    local inv = mail[i].invoice
    if not inv then return nil end
    return inv.type, inv.name, nil, inv.bid, inv.buyout, inv.deposit, inv.cut, 0, 0, 0, inv.count, true
end
function GetInboxItem(i, j)
    local it = mail[i].items and mail[i].items[j]
    if it then return it.name, it.id, nil, it.qty end
end
function TakeInboxMoney() end
function TakeInboxItem() end
function AutoLootMailItem() end

-- Containers
local bank = false
local containers = {
    [0] = { { itemID = 238371, stackCount = 30 }, { itemID = 238371, stackCount = 20 }, { itemID = 5, stackCount = 1 } },
    [-1] = { { itemID = 238365, stackCount = 40 } },
    [13] = { { itemID = 238371, stackCount = 100 } },
    [-2] = { { itemID = 6, stackCount = 1 } },
}
Enum = { BagIndex = { Backpack = 0, Bank = -1, AccountBankTab_1 = 13, Keyring = -2 } }
C_Container = {
    GetContainerNumSlots = function(i)
        if (i == -1 or i == 13) and not bank then return 28 end -- a closed bank still reports slots...
        return containers[i] and #containers[i] or 0
    end,
    GetContainerItemInfo = function(i, s)
        if (i == -1 or i == 13) and not bank then return nil end -- ...but reads them as empty
        return containers[i] and containers[i][s]
    end,
}

-- Load ----------------------------------------------------------------------------------------

local FILES = { "Core.lua", "Recorder.lua", "Prices.lua", "Inventory.lua" }
local ns = T.load(ADDON_DIR, FILES)

-- A record string as the recorder writes it (realm fixed).
local function rec(kind, t, ...)
    return table.concat({ kind, t, "Area52", ... }, "|")
end

-- A confirmed purchase; unit and total quote it, or nil to leave it unpriced.
local function buy(id, qty, unit, total)
    C_AuctionHouse.StartCommoditiesPurchase(id, qty)
    if unit then fire("COMMODITY_PRICE_UPDATED", unit, total) end
    C_AuctionHouse.ConfirmCommoditiesPurchase(id, qty)
    fire("COMMODITY_PURCHASE_SUCCEEDED")
end

-- One Auction House invoice mail in the inbox, then the money is taken. o: subject, type, money,
-- daysLeft, and the invoice's bid, buyout, deposit, cut, count.
local function sellerMail(name, o)
    mail = { {
        subject = o.subject or ("Auction successful: " .. name),
        money = o.money,
        daysLeft = o.daysLeft,
        invoice = { type = o.type or "seller", name = name, bid = o.bid, buyout = o.buyout, deposit = o.deposit, cut = o.cut, count = o.count },
    } }
    TakeInboxMoney(1)
end

-- d.inv ("item:qty" strings) as id -> qty.
local function invMap(d)
    local m = {}
    for _, s in ipairs(d.inv) do
        local id, q = s:match("^(%d+):(%d+)$")
        m[tonumber(id)] = tonumber(q)
    end
    return m
end

check(frame.registered.COMMODITY_PURCHASE_SUCCEEDED, "listens for purchases")
check(frame.registered.MAIL_INBOX_UPDATE and frame.registered.PLAYER_LOGOUT, "listens for mail and logout")

WowFlipLedgerDB = nil
fire("PLAYER_LOGIN")
local d = WowFlipLedgerDB
eq(d.schema, 1, "schema")
eq(d.interface, 120105, "stamps the client's interface number")
eq(#d.events, 0, "starts empty")

-- Buys ---------------------------------------------------------------------------------------

buy(238371, 200, 40000, 8000000)
eq(d.events[1], rec("buy", NOW, 238371, 200, 8000000), "a confirmed purchase is booked with the quoted total")

C_AuctionHouse.StartCommoditiesPurchase(238371, 10)
fire("COMMODITY_PRICE_UPDATED", 50000, 500000)
C_AuctionHouse.ConfirmCommoditiesPurchase(238371, 10)
fire("COMMODITY_PURCHASE_FAILED")
fire("COMMODITY_PURCHASE_SUCCEEDED")
eq(#d.events, 1, "a failed purchase is not booked, and a stray success is ignored")

fire("COMMODITY_PURCHASE_SUCCEEDED")
eq(#d.events, 1, "success without a confirmation is ignored")

-- No price event: price it from the listings (two lots: 5 at 100, then 100 at 120).
results = { { quantity = 5, unitPrice = 100 }, { quantity = 100, unitPrice = 120 } }
buy(238371, 20)
eq(d.events[2], rec("buy", NOW, 238371, 20, 2300), "price falls back to walking the listings")

results = {}
buy(238371, 20)
eq(#d.events, 2, "no price at all books nothing")
eq(d.missed, 1, "and counts it as missed")

-- Sales --------------------------------------------------------------------------------------

sellerMail("Wyrmfish", { money = 1900000, daysLeft = 25, bid = 2000000, buyout = 0, deposit = 5000, cut = 100000, count = 50 })
eq(d.events[3], rec("sale", NOW - 5 * DAY, 238371, 50, 2000000, 100000), "a sale is booked at the mail's date, gross and cut")

TakeInboxMoney(1)
AutoLootMailItem(1)
eq(#d.events, 3, "the same mail seen by another hook adds nothing")

sellerMail("Mystery", { money = 1, daysLeft = 20, bid = 500, deposit = 0, cut = 25, count = 1 })
eq(#d.events, 3, "a name nobody knows is not guessed")
eq(#d.unresolved, 1, "it waits instead")
eq(d.unresolved[1], rec("sale", NOW - 10 * DAY, "Mystery", 1, 500, 25), "waiting record")

ns.learn(777, "Mystery")
ns.resolveWaiting()
eq(#d.unresolved, 0, "a later-learned name releases it")
eq(d.events[4], rec("sale", NOW - 10 * DAY, 777, 1, 500, 25), "released sale is booked with its id")

-- A name we have never seen is asked of the client (it knows cached items).
sellerMail("Cached Thing", { money = 1, daysLeft = 10, bid = 1000, deposit = 0, cut = 50, count = 4 })
eq(d.events[5], rec("sale", NOW - 20 * DAY, 4242, 4, 1000, 50), "an unknown name the client can place is booked")
table.remove(d.events)

-- 238365 and 238366 share a name: ambiguous.
ns.learn(238365)
ns.learn(238366)
sellerMail("Swarmer", { money = 1, bid = 900, deposit = 0, cut = 45, count = 3 })
eq(#d.events, 4, "two items with one name are not guessed")
eq(#d.unresolved, 1, "ambiguous sale waits")
d.unresolved = {}

sellerMail("Wyrmfish", { subject = "Sale Pending: Wyrmfish", type = "seller_temp_invoice", bid = 100, deposit = 0, cut = 5, count = 1 })
eq(#d.events, 4, "a pending sale is not a sale")

sellerMail("Wyrmfish", { subject = "Auction won: Wyrmfish", type = "buyer", bid = 100, deposit = 0, cut = 0, count = 1 })
eq(#d.events, 4, "won-auction mail is not booked (the purchase was)")

sellerMail("Wyrmfish", { money = 5, bid = 0, buyout = 0, cut = 0, count = 1 })
eq(#d.events, 4, "an invoice with no price is ignored")

-- Expired and cancelled ---------------------------------------------------------------------

mail = { { subject = "Auction expired: Wyrmfish", daysLeft = 28, items = { { name = "Wyrmfish", id = 238371, qty = 120 } } } }
TakeInboxItem(1, 1)
eq(d.events[5], rec("expired", NOW - 2 * DAY, 238371, 120), "expired lot returns")
TakeInboxItem(1, 1)
eq(#d.events, 5, "taking it twice books it once")

mail = { { subject = "Auction cancelled: Wyrmfish", daysLeft = 29, items = { { name = "Wyrmfish", id = 238371, qty = 15 } } } }
TakeInboxItem(1, 1)
eq(d.events[6], rec("cancelled", NOW - 1 * DAY, 238371, 15), "cancelled lot returns")

mail = { { subject = "Hello from a friend", items = { { name = "Wyrmfish", id = 238371, qty = 1 } } } }
TakeInboxItem(1, 1)
eq(#d.events, 6, "ordinary mail is ignored")

-- Names with pipes or control characters cannot break the record format.
ns.addEvent("buy", NOW, "Bad|Realm\n", 1, 1, 1)
check(not d.events[7]:find("\n", 1, true) and select(2, d.events[7]:gsub("|", "")) == 5, "a pipe or newline in text cannot add fields")
table.remove(d.events)

-- Inventory ----------------------------------------------------------------------------------

fire("OWNED_AUCTIONS_UPDATED")
mail = { { subject = "Auction expired: Wyrmfish", items = { { name = "Wyrmfish", id = 238371, qty = 7 } } } }
fire("MAIL_INBOX_UPDATE")
fire("PLAYER_LOGOUT")

local inv = invMap(d)
-- bags 50 + auctions 75 + mail 7; closed bank and warband contribute nothing
eq(inv[238371], 132, "bags + owned auctions + mail, closed bank ignored")
check(inv[238365] == nil, "a sold lot is not stock and a closed bank is not read")
eq(inv[5], 1, "any bag item is counted")
check(inv[6] == nil, "the keyring is skipped")

bank = true
fire("BANKFRAME_OPENED")
fire("PLAYER_LOGOUT")
inv = invMap(d)
eq(inv[238371], 232, "an open bank adds its items and the warband bank once")
eq(inv[238365], 40, "bank item")

bank = false
fire("PLAYER_LOGOUT")
eq(d.inv[1] ~= nil and #d.inv > 0, true, "inventory is written")
eq(invMap(d)[238371], 232, "a later logout with the bank closed keeps the last bank count")

local keys = 0
for k in pairs(d.chars) do
    keys = keys + 1
    check(k:match("^%x%x%x%x%x%x%x%x$") ~= nil, "characters are keyed by a hash")
    check(not k:find("Player", 1, true), "the GUID is not stored")
end
eq(keys, 1, "one character")

-- Second character shares the warband bank but has its own bags.
UnitGUID = function() return "Player-3676-0FFFFFFF" end
containers[0] = { { itemID = 238371, stackCount = 1 } }
bank = false
fire("PLAYER_LOGIN")
fire("PLAYER_LOGOUT")
eq(invMap(d)[238371], 233, "a second character adds its own stock; the warband bank is not doubled")

-- An identical sale collected on another character is its own sale; the same mail is still booked once.
local before = #d.events
sellerMail("Wyrmfish", { money = 1900000, daysLeft = 25, bid = 2000000, buyout = 0, deposit = 5000, cut = 100000, count = 50 })
eq(#d.events, before + 1, "the same sale on a second character is booked")
TakeInboxMoney(1)
eq(#d.events, before + 1, "and that mail seen again adds nothing")

-- Deposits -----------------------------------------------------------------------------------

local function post(id, qty, confirm)
    C_AuctionHouse.PostCommodity({ id = id }, 2, qty, 100)
    if confirm ~= false then fire("AUCTION_HOUSE_AUCTION_CREATED", 1) end
end
local function takeItems(subject, id, qty, days)
    mail = { { subject = subject, daysLeft = days or 29, items = { { name = "X", id = id, qty = qty } } } }
    TakeInboxItem(1, 1)
end
local function deposits()
    local out = {}
    for _, e in ipairs(d.events) do
        if e:match("^deposit|") then out[#out + 1] = e end
    end
    return out
end
local function lot(id, qty, dep) return string.format("%d|%d|%d|%d|Area52", id, NOW, qty, dep) end

d.events, d.lots, d.depositMissed = {}, {}, 0

post(238371, 100)
eq(d.lots[1], lot(238371, 100, 2000), "a confirmed post is an open lot with its deposit")

-- A sale of 40 uses 40% of the lot; the deposit comes back, nothing is lost.
sellerMail("Wyrmfish", { money = 1, daysLeft = 25, bid = 100000, buyout = 0, deposit = 800, cut = 5000, count = 40 })
eq(d.lots[1], lot(238371, 60, 1200), "a sale uses up part of the lot and its share of the deposit")
eq(#deposits(), 0, "a sale loses no deposit")

takeItems("Auction expired: Wyrmfish", 238371, 60)
eq(deposits()[1], rec("deposit", NOW - DAY, 238371, 60, 1200), "the rest expiring loses what is left of the deposit")
eq(#d.lots, 0, "the lot is used up")

post(555, 10)
takeItems("Auction cancelled: X", 555, 10)
eq(deposits()[2], rec("deposit", NOW - DAY, 555, 10, 200), "a cancel loses the deposit too")

post(600, 10)
post(600, 30)
takeItems("Auction expired: Y", 600, 20)
eq(deposits()[3], rec("deposit", NOW - DAY, 600, 20, 400), "oldest lots go first, a lot's share is pro rata")
eq(d.lots[1], lot(600, 20, 400), "the rest of the second lot stays open")
d.lots = {}

takeItems("Auction expired: Z", 700, 5)
eq(#deposits(), 3, "an expiry with no matching post books nothing")
eq(d.depositMissed, 1, "and is counted")

post(800, 5, false)
fire("AUCTION_HOUSE_POST_ERROR")
post(801, 1)
eq(#d.lots, 1, "a post the game rejected is not kept")
eq(d.lots[1], lot(801, 1, 20), "only the confirmed one is")
d.lots = {}

ns.addLot(1, NOW - 50 * DAY, 1, 1)
ns.addLot(2, NOW, 1, 1)
eq(#d.lots, 1, "a lot too old to be collected is dropped")

post(900, 1, false)
fire("AUCTION_HOUSE_AUCTION_CREATED", 2)
eq(#d.lots, 2, "a post the client confirmed late still counts")

-- Lots are per realm, and a lot past its mail life never matches.
d.lots, d.events = {}, {}
post(950, 10)
function GetNormalizedRealmName() return "Elsewhere" end
takeItems("Auction expired: W", 950, 10)
eq(#deposits(), 0, "a lot on another realm is not used")
function GetNormalizedRealmName() return "Area52" end
eq(#d.lots, 1, "and stays open")
eq(select(2, ns.takeLots(950, 10, "Area52", "", NOW + 41 * DAY)), 0, "a lot past its mail life does not match")

d.events, d.lots = {}, {}

-- Identical mails ------------------------------------------------------------------------------
-- Several auctions of one item expiring together send identical mails: each is booked. A repeated
-- hook call on one mail (another hook, a click per attachment, a take refused for full bags) is not.

local function countOf(kind)
    local n = 0
    for _, e in ipairs(d.events) do
        if e:match("^" .. kind .. "|") then n = n + 1 end
    end
    return n
end
local function expiryMail(qty, n)
    local items = {}
    for j = 1, n or 1 do items[j] = { name = "Wyrmfish", id = 238371, qty = qty } end
    return { subject = "Auction expired: Wyrmfish", daysLeft = 29, items = items }
end

-- Two identical mails side by side, then the first one gone so the second moves to index 1.
mail = { expiryMail(20), expiryMail(20) }
TakeInboxItem(1, 1)
TakeInboxItem(1, 1)
eq(countOf("expired"), 1, "a mail taken twice before it is gone is booked once")
table.remove(mail, 1)
TakeInboxItem(1, 1)
eq(countOf("expired"), 2, "an identical mail that moved into its index is booked too")

d.events = {}
mail = { expiryMail(20), expiryMail(20) }
AutoLootMailItem(2)
AutoLootMailItem(1)
AutoLootMailItem(2)
eq(countOf("expired"), 2, "two identical mails in the inbox are both booked, each once")

-- One mail with three identical stacks, taken one attachment at a time.
d.events = {}
mail = { expiryMail(200, 3) }
TakeInboxItem(1, 1)
TakeInboxItem(1, 1)
eq(countOf("expired"), 1, "a click on an attachment not yet taken books it once")
table.remove(mail[1].items, 1)
TakeInboxItem(1, 1)
mail[1].items[1] = nil
TakeInboxItem(1, 2)
AutoLootMailItem(1)
eq(countOf("expired"), 3, "each stack of the mail is booked once, whether the slots move up or not")

d.events = {}
mail = { expiryMail(50, 2) }
TakeInboxItem(1, 1)
AutoLootMailItem(1)
eq(countOf("expired"), 2, "loot all after one attachment books only the rest")
TakeInboxMoney(1)
eq(countOf("expired"), 2, "taking money books no items")

-- Two identical sales: each is booked; the same one seen again is not.
d.events = {}
local saleMail = { subject = "Auction successful: Wyrmfish", money = 95000, daysLeft = 25,
    invoice = { type = "seller", name = "Wyrmfish", bid = 100000, buyout = 0, deposit = 0, cut = 5000, count = 10 } }
mail = { saleMail, saleMail }
TakeInboxMoney(1)
AutoLootMailItem(1)
TakeInboxMoney(1)
eq(countOf("sale"), 1, "one sale mail touched by several hooks is booked once")
TakeInboxMoney(2)
eq(countOf("sale"), 2, "an identical second sale is booked")
mail = {}
fire("MAIL_INBOX_UPDATE")
mail = { saleMail }
fire("MAIL_INBOX_UPDATE")
TakeInboxMoney(1)
eq(countOf("sale"), 3, "an identical sale arriving after the inbox emptied is booked")

-- A take the server refused (bags full) leaves the mail as it was: trying again books nothing.
d.events = {}
mail = { expiryMail(30) }
TakeInboxItem(1, 1)
fire("MAIL_INBOX_UPDATE")
TakeInboxItem(1, 1)
eq(countOf("expired"), 1, "retrying a refused take books it once")

d.events, d.lots = {}, {}
mail = {}

-- Prune --------------------------------------------------------------------------------------

ns.MAX_EVENTS, ns.TRIM_SLACK = 5, 2
local kept = d.events
d.events = {}
for i = 1, 8 do ns.addEvent("expired", NOW + i, "Area52", 1, i) end
eq(#d.events, 5, "the log is cut back to the cap once it is past the slack")
eq(d.events[1], rec("expired", NOW + 4, 1, 4), "oldest dropped")
eq(d.events[#d.events], rec("expired", NOW + 8, 1, 8), "newest kept")
ns.addEvent("expired", NOW + 9, "Area52", 1, 9)
eq(#d.events, 6, "within the slack nothing is copied")
-- Record numbers stay with their rows across a trim.
eq(ns.seqAt(d, 6), d.seq, "the newest row is d.seq")
eq(ns.seqAt(d, 1), d.seq - 5, "a trimmed log counts back from it")
-- Rows from before record numbers stay 0 while some of them remain.
d.events = {}
for i = 1, 4 do d.events[i] = rec("expired", NOW + i, 1, i) end
for i = 5, 8 do ns.addEvent("expired", NOW + i, "Area52", 1, i) end
eq(#d.events, 5, "trimmed")
eq(d.events[1], rec("expired", NOW + 4, 1, 4), "one legacy row left")
eq(ns.seqAt(d, 1), 0, "a legacy row stays 0 after a trim")
eq(ns.seqAt(d, 2), d.seq - 3, "the first numbered row")
eq(ns.seqAt(d, 5), d.seq, "the newest row")
local decoded = ns.decoded(d.events)
check(decoded.seq[1] == 0 and decoded.seq[5] == d.seq, "the decoded log carries the record numbers")
d.events = kept

-- Saves: each logout (or /reload) records the newest record number, once per new record.
d.saves = {}
fire("PLAYER_LOGOUT")
eq(d.saves[1], string.format("%d|%d", NOW, d.seq), "a save records time and record number")
fire("PLAYER_LOGOUT")
eq(#d.saves, 1, "no new record, no new save")
ns.addEvent("expired", NOW + 20, "Area52", 1, 1)
fire("PLAYER_LOGOUT")
eq(d.saves[2], string.format("%d|%d", NOW, d.seq), "a new record, a new save")
local maxSaves = ns.MAX_SAVES
ns.MAX_SAVES = 2
ns.addEvent("expired", NOW + 21, "Area52", 1, 1)
fire("PLAYER_LOGOUT")
eq(#d.saves, 2, "saves are capped")
eq(d.saves[2], string.format("%d|%d", NOW, d.seq), "the newest save kept")
-- A record added during logout (a sale released by ns.resolveWaiting) is inside the save.
local resolve = ns.resolveWaiting
ns.resolveWaiting = function() ns.addEvent("buy", NOW, "Realm", 1, 1, 1) end
fire("PLAYER_LOGOUT")
ns.resolveWaiting = resolve
eq(d.saves[#d.saves], string.format("%d|%d", NOW, d.seq), "a record added at logout is in that save")
table.remove(d.events)
ns.MAX_SAVES = maxSaves
table.remove(d.events)
table.remove(d.events)

-- Status -------------------------------------------------------------------------------------

local status = ns.recorderStatus()
check(status:find("interface 120105", 1, true) ~= nil, "status reports the interface number")
check(status:find("auction house API present", 1, true) ~= nil, "status reports the auction API")

-- Missing APIs must not break loading (another client flavour).
do
    local saved = { C_AuctionHouse = C_AuctionHouse, C_Container = C_Container, TakeInboxMoney = TakeInboxMoney }
    local onEvent = frame.OnEvent
    C_AuctionHouse, C_Container, TakeInboxMoney = nil, nil, nil
    local ns2 = T.load(ADDON_DIR, FILES)
    fire("PLAYER_LOGIN")
    fire("PLAYER_LOGOUT")
    check(ns2.recorderStatus():find("missing", 1, true) ~= nil, "no auction API is reported, not an error")
    C_AuctionHouse, C_Container, TakeInboxMoney = saved.C_AuctionHouse, saved.C_Container, saved.TakeInboxMoney
    frame.OnEvent = onEvent
end

-- An empty realm answer falls back to the last good realm; saved records without one are repaired.
ns.realm()
function GetNormalizedRealmName() return "" end
eq(ns.realm(), "Area52", "empty realm answer uses the last known realm")

-- Both realm calls empty (Forever): UnitFullName answers, and the character keeps its own realm.
do
    local guid = UnitGUID
    UnitFullName = function() return "Me", "Forever One" end
    eq(ns.realm(), "Forever One", "UnitFullName answers when the realm calls are empty")
    UnitFullName = nil
    ns.db().realm = "Other"
    eq(ns.realm(), "Forever One", "the character's remembered realm beats the account's last realm")
    UnitGUID = function() return nil end
    eq(ns.realm(), "Other", "no GUID yet: no per-character realm")
    UnitGUID = guid
end
function GetNormalizedRealmName() return "Area52" end
ns.realm()

-- Migration for files saved before records were held: one realm in the file fills the gaps; with
-- several realms nothing is guessed.
do
    local m = { events = { "buy|100||5|2|50", "sale|101|Area52|5|1|40|2" }, unresolved = { "sale|102||Foo|1|9|0" }, lots = { "5|9|1|2|" }, realm = "" }
    ns.repairRealms(m)
    eq(m.events[1], "buy|100|Area52|5|2|50", "one realm in the file: gap filled")
    eq(m.events[2], "sale|101|Area52|5|1|40|2", "records with a realm are untouched")
    eq(m.unresolved[1], "sale|102|Area52|Foo|1|9|0", "unresolved sales are repaired too")
    eq(m.lots[1], "5|9|1|2|Area52", "lot without realm takes the known realm")

    local two = { events = { "buy|1||5|2|50", "buy|2|A|5|1|40", "buy|3||5|1|40", "buy|4|B|5|1|40" }, unresolved = {}, realm = "" }
    ns.repairRealms(two)
    eq(two.events[1], "buy|1||5|2|50", "several realms: leading gap not guessed")
    eq(two.events[3], "buy|3||5|1|40", "several realms: middle gap not guessed")

    local again = { events = { "buy|1||5|2|50" }, unresolved = {}, realm = "X", realmRepaired = true }
    ns.repairRealms(again)
    eq(again.events[1], "buy|1||5|2|50", "runs once")
end

-- A record with no realm is held, not guessed, and booked once the character's realm is known.
do
    local db = ns.db()
    local before = #db.events
    db.charRealms = {}
    function GetNormalizedRealmName() return "" end
    eq(ns.realm(), "", "no realm known for this character: empty, not another character's realm")

    buy(238371, 5, 100, 500)
    eq(#db.events, before, "a buy with no realm is not written")
    eq(#db.pendingRealm, 1, "it is held instead")

    sellerMail("Wyrmfish", { bid = 900, cut = 45, count = 3 })
    takeItems("Auction expired: Held", 238371, 2)
    eq(#db.pendingRealm, 3, "sales and expiries are held too")

    db.pendingRealm[#db.pendingRealm + 1] = { op = "buy", key = "someone-else", t = NOW, id = 1, qty = 1, a = 1 }
    fire("PLAYER_ENTERING_WORLD")
    eq(#db.events, before, "still no realm: nothing flushed")

    function GetNormalizedRealmName() return "Area52" end
    fire("PLAYER_ENTERING_WORLD")
    eq(db.events[before + 1], rec("buy", NOW, 238371, 5, 500), "held buy is booked with the realm")
    check(db.events[before + 2] and db.events[before + 2]:find("^sale|%d+|Area52|238371|3|900|45$"), "held sale is booked")
    check(db.events[before + 3] and db.events[before + 3]:find("^expired|%d+|Area52|238371|2$"), "held expiry is booked")
    eq(#db.pendingRealm, 1, "another character's held records stay for that character")
    db.pendingRealm = {}

    ns.MAX_PENDING = 2
    function GetNormalizedRealmName() return "" end
    db.charRealms = {}
    for i = 1, 4 do buy(238371, i, 100, 100 * i) end
    eq(#db.pendingRealm, 2, "held records are capped")
    eq(db.pendingRealm[1].qty, 3, "the oldest are dropped")
    ns.MAX_PENDING = 500
    db.pendingRealm = {}
    function GetNormalizedRealmName() return "Area52" end
    ns.realm()
end

-- Gold ---------------------------------------------------------------------------------------

do
    local db = ns.db()
    db.gold, db.warbandMoney = nil, nil
    for _, c in pairs(db.chars) do c.money = nil end
    T.now = NOW

    local getMoney = GetMoney
    GetMoney = nil
    fire("PLAYER_LOGOUT")
    eq(db.gold, nil, "no gold known: nothing is written")
    GetMoney = getMoney

    playerMoney = 120000
    fire("PLAYER_MONEY")
    fire("PLAYER_LOGOUT")
    eq(db.gold[1], NOW .. "|120000", "the character's gold is the day's total")
    playerMoney = 125000
    fire("PLAYER_MONEY")
    fire("PLAYER_LOGOUT")
    eq(#db.gold, 1, "one total per UTC day")
    eq(db.gold[1], NOW .. "|125000", "the day's last save wins")

    Enum.BankType = { Account = 2 }
    C_Bank = { FetchDepositedMoney = function(t) return t == 2 and 30000 or nil end }
    fire("ACCOUNT_MONEY")
    T.now = NOW + DAY
    fire("PLAYER_LOGOUT")
    eq(#db.gold, 2, "a new day adds a total")
    eq(db.gold[2], (NOW + DAY) .. "|155000", "the warband bank is added")

    local current = UnitGUID
    UnitGUID = function() return "Player-3676-0EEEEEEE" end
    playerMoney = 7
    fire("PLAYER_LOGIN")
    fire("PLAYER_LOGOUT")
    eq(db.gold[2], (NOW + DAY) .. "|155007", "each character adds its own last known gold")

    ns.MAX_GOLD_DAYS = 2
    T.now = NOW + 2 * DAY
    fire("PLAYER_LOGOUT")
    eq(#db.gold, 2, "totals are capped")
    check(db.gold[1]:find("^" .. (NOW + DAY) .. "|") ~= nil, "the oldest day is dropped")
    check(ns.recorderStatus():find("gold kept for 2 days", 1, true) ~= nil, "/wfl recorder reports gold days")

    ns.MAX_GOLD_DAYS = 400
    C_Bank, Enum.BankType = nil, nil
    UnitGUID = current
    fire("PLAYER_LOGIN")
    T.now = NOW
end

-- Logging out: the client answers gold and bags as 0 and empty before the save ------------------

do
    local db = ns.db()
    local container, getMoney, gold = C_Container, GetMoney, db.gold
    db.gold = nil
    playerMoney = 4200
    fire("PLAYER_ENTERING_WORLD")
    fire("BAG_UPDATE_DELAYED")
    local c = db.chars[ns.charKey()]
    local held = 0
    for _, qty in pairs(c.bags) do held = held + qty end
    check(held > 0, "bags are read while playing")

    Enum.BankType = { Account = 2 }
    C_Bank = { FetchDepositedMoney = function() return 0 end }
    db.warbandMoney = 900
    fire("PLAYER_ENTERING_WORLD")
    eq(db.warbandMoney, 900, "a warband 0 at login is not trusted")

    local function empty(info)
        GetMoney = function() return 0 end
        C_Container = { GetContainerNumSlots = function() return info and 16 or 0 end, GetContainerItemInfo = function() end }
    end
    for _, slots in ipairs({ true, false }) do
        empty(slots)
        fire("PLAYER_LEAVING_WORLD")
        fire("PLAYER_MONEY")
        fire("ACCOUNT_MONEY")
        fire("BAG_UPDATE_DELAYED")
        fire("PLAYER_LOGOUT")
        eq(c.money, 4200, "logging out keeps the gold seen in play")
        eq(db.warbandMoney, 900, "and the warband bank's")
        local now = 0
        for _, qty in pairs(c.bags) do now = now + qty end
        eq(now, held, "and the bags")
    end

    GetMoney, C_Container = getMoney, container
    playerMoney = 4300
    fire("PLAYER_ENTERING_WORLD")
    eq(c.money, 4300, "after zoning gold is read again")
    fire("ACCOUNT_MONEY")
    eq(db.warbandMoney, 0, "an emptied warband bank is believed in play")

    local moneys = {}
    for k, ch in pairs(db.chars) do moneys[k], ch.money = ch.money, 0 end
    db.gold = nil
    fire("PLAYER_LOGOUT")
    eq(db.gold, nil, "a total of 0 is not written")
    for k, m in pairs(moneys) do db.chars[k].money = m end

    db.gold, db.warbandMoney = gold, nil
    C_Bank, Enum.BankType = nil, nil
    playerMoney = 7
    fire("PLAYER_MONEY")
end

-- Copper past 2^31 -----------------------------------------------------------------------------
-- A client whose %d is 32-bit would wrap these negative; emulate one by refusing them.

do
    local db = ns.db()
    local format = string.format
    string.format = function(fmt, ...)
        local args, i = { ... }, 0
        for spec in fmt:gmatch("%%[-+ #0]*%d*%.?%d*(%a)") do
            i = i + 1
            if (spec == "d" or spec == "i") and math.abs(tonumber(args[i]) or 0) > 2147483647 then
                error("%d given " .. tostring(args[i]), 2)
            end
        end
        return format(fmt, ...)
    end

    local ok, err = pcall(function()
        buy(238371, 1000, 4000000, 4000000000)
        eq(db.events[#db.events], rec("buy", NOW, 238371, 1000, "4000000000"), "a buy above 2^31 copper is written exactly")

        playerMoney = 3000000000
        fire("PLAYER_MONEY")
        fire("PLAYER_LOGOUT")
        local want = db.warbandMoney or 0
        for _, c in pairs(db.chars) do want = want + (c.money or 0) end
        check(want > 2 ^ 31, "the gold total is past 2^31")
        eq(db.gold[#db.gold], NOW .. "|" .. format("%.0f", want), "gold above 2^31 copper is written exactly")
    end)
    string.format = format
    check(ok, "no %d of a large number: " .. tostring(err))
    table.remove(db.events)
    playerMoney = 7
    fire("PLAYER_MONEY")
end

-- Characters not seen for CHAR_DAYS are dropped --------------------------------------------------

do
    local db = ns.db()
    db.chars.deadbeef = { t = NOW - 91 * DAY, money = 1000000, bags = { [999] = 5 } }
    db.chars.abcd0000 = { t = NOW - 89 * DAY, money = 20, bags = { [998] = 1 } }
    db.chars.feed0000 = { money = 30, bags = { [997] = 2 } }
    fire("PLAYER_LOGOUT")

    check(db.chars.deadbeef == nil, "a character not seen for 91 days is dropped")
    check(db.chars.abcd0000 ~= nil, "one seen 89 days ago is kept")
    eq(db.chars.feed0000 and db.chars.feed0000.t, NOW, "one with no stamp starts its clock now")
    local inv = invMap(db)
    check(inv[999] == nil and inv[998] == 1 and inv[997] == 2, "a dropped character's stock no longer counts")
    local want = db.warbandMoney or 0
    for _, c in pairs(db.chars) do want = want + (c.money or 0) end
    check(want < 1000000, "nor its gold")
    eq(db.gold[#db.gold], NOW .. "|" .. want, "the day's total leaves it out")

    T.now = NOW + 60 * DAY
    fire("PLAYER_LOGIN")
    eq(db.chars[ns.charKey()].t, NOW + 60 * DAY, "logging in marks the character as seen")
    T.now = NOW + 100 * DAY
    fire("PLAYER_LOGOUT")
    check(db.chars[ns.charKey()] ~= nil, "the character playing is never dropped")
    check(db.chars.abcd0000 == nil and db.chars.feed0000 == nil, "the others age out")
    T.now = NOW
end

T.done()
