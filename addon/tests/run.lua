-- Loads the addon under plain Lua 5.1 with stubbed WoW APIs and a sample feed.
-- It checks logic and that nothing errors; it cannot show how the UI looks or behaves in game.
-- Run with addon/tests/run.sh.

local FEED_FILE = assert(arg[1], "usage: lua run.lua <feed.lua> <addon dir> <import.txt>")
local ADDON_DIR = assert(arg[2])
local IMPORT = assert(arg[3])

local T = dofile((arg[0]:match("^(.*)[/\]") or ".") .. "/harness.lua")
local check, eq = T.check, T.eq

-- WoW API stubs -------------------------------------------------------------------------------

T.stubClock()
function GetCoinTextureString(n)
    return string.format("%dg%02ds%02dc", math.floor(n / 10000), math.floor(n / 100) % 100, n % 100)
end
strlower = string.lower
strtrim = function(s) return (s:gsub("^%s+", ""):gsub("%s+$", "")) end
tinsert = table.insert
UISpecialFrames = {}
SlashCmdList = {}
Enum = { TooltipDataType = { Item = 0 }, TooltipDataLineType = { SellPrice = 11 } }

-- Item names as the client knows them; the feed carries ids only.
local NAMES = { [238371] = "Wyrmfish", [238365] = 'Swarmer |cffff0000"Quoted"|r' }
function GetItemInfo(id) return NAMES[id] end

local hook
TooltipDataProcessor = { AddTooltipPostCall = function(_, f) hook = f end }

local printed = {}
function print(...) printed[#printed + 1] = table.concat({ ... }, " ") end

-- Calls fn and returns the lines it printed.
local function said(fn, ...)
    printed = {}
    fn(...)
    return printed
end

local texts = {}

local function mock()
    local o = { _scripts = {}, _shown = false }
    return setmetatable(o, {
        __index = function(t, k)
            if k == "CreateFontString" or k == "CreateTexture" then
                return function() return mock() end
            elseif k == "SetText" then
                return function(self, s) self._text = s; texts[#texts + 1] = s end
            elseif k == "SetScript" then
                return function(self, name, f) self._scripts[name] = f end
            elseif k == "Show" then
                return function(self) self._shown = true end
            elseif k == "Hide" then
                return function(self) self._shown = false end
            elseif k == "IsShown" then
                return function(self) return self._shown end
            elseif k == "GetText" then
                return function(self) return self._text end
            elseif k == "GetFrameLevel" then
                return function() return 1 end
            end
            return function(self) return self end
        end,
    })
end

-- Newest frame of each type, so tests can reach unnamed children (edit box, button).
local newest = {}

function CreateFrame(kind, name)
    local f = mock()
    if name then _G[name] = f end
    newest[kind] = f
    return f
end

-- Load the addon the way WoW does: every file gets the addon name and a shared table -----------

local ns = T.load(ADDON_DIR, { "Core.lua", "Recorder.lua", "Prices.lua", "Inventory.lua", "Tooltip.lua", "Panel.lua", "Import.lua", "Alerts.lua" })

-- Fresh saved variables holding `feed`, as after a /wfl import.
local FEED
local function reset(feed)
    FEED = feed
    WowFlipLedgerDB = { feed = feed }
    ns._index = nil
end

reset(dofile(FEED_FILE))
eq(FEED.game, "retail", "fixture loaded")
check(hook ~= nil, "tooltip hook registered")

-- Tooltip lines ------------------------------------------------------------------------------

local function lineMap(lines)
    local m = {}
    for _, l in ipairs(lines) do m[l[1]] = l end
    return m
end

local wf = lineMap(assert(ns.tooltipLines(238371)))
eq(wf["Held"][2], "20 (avg 38g00s00c)", "held line")
eq(wf["Unrealized"][3], "green", "profit is green")
eq(wf["Market"][2], "below typical", "below chip")
check(wf["Buy target"] == nil, "no watchlist lines")

local sw = lineMap(assert(ns.tooltipLines(238365)))
eq(sw["Unrealized"][3], "red", "underwater is red")
eq(sw["Unrealized"][2], "-0g15s00c", "negative money")
eq(sw["Market"][2], "collecting data", "no derived numbers yet")

local np = lineMap(assert(ns.tooltipLines(242639)))
eq(np["Floor now"][2], "no price yet", "no floor")
check(np["Unrealized"] == nil, "no unrealized without a price")
check(np["Market"][2] == "collecting data", "unpriced item is collecting data")

check(ns.tooltipLines(1) == nil, "unknown item has no lines")

-- Tooltip hook -------------------------------------------------------------------------------

local function tooltip()
    local t = { lines = {} }
    function t:AddLine(s) self.lines[#self.lines + 1] = s end
    function t:AddDoubleLine(l, r) self.lines[#self.lines + 1] = l .. "=" .. r end
    return t
end

local tt = tooltip()
hook(tt, { id = 238371 })
check(#tt.lines > 3, "hook adds lines for a ledger item")
eq(tt.lines[2], "WoW Flip Ledger", "hook adds a heading")
eq(tt.lines[3], "  Held=20 (avg 38g00s00c)", "ledger lines are indented under the heading")
tt = tooltip(); hook(tt, { id = 1 })
eq(#tt.lines, 0, "hook ignores other items")
tt = tooltip(); hook(tt, {})
eq(#tt.lines, 0, "hook ignores data without an id")
tt = tooltip(); hook(nil, { id = 238371 })
eq(#tt.lines, 0, "hook ignores a missing tooltip")

issecretvalue = function() return true end
tt = tooltip(); hook(tt, { id = 238371 })
eq(#tt.lines, 0, "hook ignores secret values")
issecretvalue = nil

-- Vendor line: GetItemInfo returns the unit sell price 11th.
local realGetItemInfo = GetItemInfo
local SELL = { [999] = 3, [238371] = 10, [555] = 0 }
function GetItemInfo(id)
    if SELL[id] == nil then return nil end
    return "n", "l", 1, 1, 1, "t", "s", 200, "", 0, SELL[id]
end
local function sellData(id, price)
    return { id = id, lines = { { type = 0 }, { type = 11, price = price } } }
end

tt = tooltip(); hook(tt, sellData(999, 15))
eq(#tt.lines, 2, "stack: spacer and vendor line")
eq(tt.lines[2], "Vendor sell=0g00s03c each (x5)", "stack vendor line")
check(not tt.lines[3], "no ledger heading for a non-ledger item")

tt = tooltip(); hook(tt, sellData(999, 3))
eq(#tt.lines, 0, "single item adds nothing")
tt = tooltip(); hook(tt, sellData(999, nil))
eq(#tt.lines, 0, "a Sell Price line without a price adds nothing")
tt = tooltip(); hook(tt, { id = 999, lines = { { type = 0 } } })
eq(#tt.lines, 2, "no SellPrice line: spacer and vendor line")
eq(tt.lines[2], "Vendor sell=0g00s03c", "no SellPrice line shows the unit price")
tt = tooltip(); hook(tt, { id = 999 })
eq(tt.lines[2], "Vendor sell=0g00s03c", "no lines at all shows the unit price")
tt = tooltip(); hook(tt, { id = 555, lines = { { type = 0 } } })
eq(#tt.lines, 0, "no SellPrice line, zero sell price adds nothing")
tt = tooltip(); hook(tt, { id = 777, lines = { { type = 0 } } })
eq(#tt.lines, 0, "no SellPrice line, unknown sell price adds nothing")
tt = tooltip(); hook(tt, sellData(555, 15))
eq(#tt.lines, 0, "zero sell price adds nothing")
tt = tooltip(); hook(tt, sellData(777, 15))
eq(#tt.lines, 0, "unknown sell price adds nothing")

tt = tooltip(); hook(tt, sellData(238371, 30))
eq(tt.lines[2], "Vendor sell=0g00s10c each (x3)", "ledger item stack vendor line")
eq(tt.lines[3], "WoW Flip Ledger", "ledger heading after vendor line")
check(#tt.lines > 4, "ledger lines follow")
GetItemInfo = realGetItemInfo

-- Rows---------------------------------------------------------------------------------------

local pos = ns.rows()
eq(#pos, 3, "three positions")
eq(pos[1].cells[1], "Wyrmfish", "first position")
eq(pos[1].cells[6], "profit, below typical", "status text")
eq(pos[1].colors[5], "green", "unrealized color")
eq(pos[2].cells[1], 'Swarmer ||cffff0000"Quoted"||r', "pipes in names are escaped")
eq(pos[3].cells[4], "-", "missing floor is a dash")
eq(pos[3].cells[6], "no price", "unpriced status")

eq(pos[3].cells[1], "Item #242639", "an unknown name falls back to the id")

-- Freshness ----------------------------------------------------------------------------------

local text, color = ns.freshness()
eq(text, "Data as of just now", "fresh data")
eq(color, "gray", "fresh color")

T.now = 1700000000 + 3 * 3600
text = ns.freshness()
eq(text, "Data as of 3 h ago", "hours")

T.now = 1700000000 + 2 * 86400
text, color = ns.freshness()
check(text:find("old"), "old data warns")
eq(color, "amber", "old data color")

T.now = 1700000000
FEED.prices_stale = true
text = ns.freshness()
check(text:find("prices stale"), "stale prices are flagged")
FEED.prices_stale = false

-- Login notice -------------------------------------------------------------------------------

reset(FEED)
eq(#said(ns.announce), 0, "fresh data: nothing to say at login")

T.now = FEED.generated_at + 3 * 86400
local out = said(ns.announce)
check(out[1] and out[1]:find("Upload again", 1, true), "old data warns at login")
T.now = 1700000000

reset(nil)
eq(#said(ns.announce), 1, "no data prints one hint")
eq(#said(ns.announce), 0, "the hint is shown once")
check(ns.tooltipLines(238371) == nil, "no data, no tooltip lines")
eq(#ns.rows(), 0, "no data, no rows")
check(select(1, ns.freshness()):find("No data yet"), "no data message")

-- Panel and slash command --------------------------------------------------------------------

reset(dofile(FEED_FILE))
texts = {}
SlashCmdList["WOWFLIPLEDGER"]("")
check(WowFlipLedgerFrame ~= nil and WowFlipLedgerFrame:IsShown(), "/wfl opens the panel")
WowFlipLedgerFrame._scripts.OnShow()

local function has(s)
    for _, t in ipairs(texts) do if t == s then return true end end
    return false
end
check(has("Wyrmfish"), "panel shows a position")
check(has("Held"), "positions header")
check(select(1, ns.freshness()) ~= nil, "freshness text")

SlashCmdList["WOWFLIPLEDGER"]("")
check(not WowFlipLedgerFrame:IsShown(), "/wfl again closes it")

-- An empty panel says why instead of showing a blank window.
local function sawText(prefix)
    for _, t in ipairs(texts) do
        if t:sub(1, #prefix) == prefix then return true end
    end
    return false
end

local saved = FEED
reset(nil)
texts = {}
SlashCmdList["WOWFLIPLEDGER"]("")
WowFlipLedgerFrame._scripts.OnShow()
check(sawText("No ledger data yet"), "no data: the panel explains what to do")
check(sawText("No data yet"), "no data: the header line says so")

reset({ generated_at = T.now, positions = {}, summary = { realized = 0, unrealized = 0 } })
texts = {}
WowFlipLedgerFrame._scripts.OnShow()
check(sawText("No open positions"), "no positions: the panel says so")

reset(saved)
SlashCmdList["WOWFLIPLEDGER"]("")
check(not WowFlipLedgerFrame:IsShown(), "closed again")

eq(#said(SlashCmdList["WOWFLIPLEDGER"], "status"), 1, "/wfl status")
eq(#said(SlashCmdList["WOWFLIPLEDGER"], "help"), 2, "/wfl help")
eq(said(SlashCmdList["WOWFLIPLEDGER"], "  STATUS  ")[1], said(SlashCmdList["WOWFLIPLEDGER"], "status")[1], "commands are trimmed and case-insensitive")

-- Import string (golden line from the site's AddonImportStringTest) ---------------------------

local golden = assert(io.open(IMPORT)):read("*l")
local feed, err = ns.parseImport(golden, 120105)
check(feed ~= nil, "golden line parses: " .. tostring(err))
eq(feed.game, "retail", "game")
eq(feed.through, 1764290000, "through")
eq(feed.margin, 15, "margin")
eq(feed.summary.realized, 1234567, "realized")
eq(#feed.positions, 2, "two positions")
eq(feed.positions[1].status, "profit", "status")
eq(feed.positions[1].market, "below", "market")
eq(feed.positions[1].unrealized, 24000, "unrealized")
check(feed.positions[1].stats_ready, "stats ready")
check(feed.positions[2].floor == nil and feed.positions[2].status == nil, "nulls stay nil")

check(ns.parseImport(golden, nil) ~= nil, "an unknown client accepts any game")
check(ns.parseImport("  " .. golden:sub(1, 40) .. "\n" .. golden:sub(41) .. "\r\n", 120105) ~= nil, "pasted line breaks are ignored")
local _, why = ns.parseImport(golden, 16001)
check(why and why:find("for Retail and this is Forever"), "wrong game is refused: " .. tostring(why))
_, why = ns.parseImport(golden:sub(1, 120) .. golden:sub(-9), 120105)
check(why and why:find("cut off"), "a cut-off paste is refused")
_, why = ns.parseImport(golden:sub(1, -2) .. (golden:sub(-1) == "0" and "1" or "0"), 120105)
check(why and why:find("cut off"), "a wrong checksum is refused")
_, why = ns.parseImport("hello", 120105)
check(why and why:find("not ledger text"), "random text is refused")
local v2 = golden:gsub("^WFL1", "WFL2"):gsub(":%x+$", "")
_, why = ns.parseImport(v2 .. ":" .. ns.adler32(v2), 120105)
check(why and why:find("newer version"), "a newer format asks for an update")

-- Signed bodies, so only the named check can refuse them.
local function signed(body) return body .. ":" .. ns.adler32(body) end
local goldenBody = golden:gsub(":%x+$", "")
_, why = ns.parseImport(signed((goldenBody:gsub("^WFL1:retail:", "WFL1:xx:"))), nil)
check(why and why:find("unknown game"), "an unknown game is refused: " .. tostring(why))
local short = goldenBody:gsub(",p,b,1;", ",p,1;")
check(short ~= goldenBody, "short position built")
_, why = ns.parseImport(signed(short), 120105)
check(why and why:find("damaged"), "a position with 11 fields is refused: " .. tostring(why))

-- ns.merge edge cases on small feeds ----------------------------------------------------------

local function oneFeed(through)
    return {
        through = through, margin = 0,
        summary = { realized = 100, unrealized = 500 },
        positions = { { item_id = 1, held = 40, avg_cost = 45000, unrealized = 500 } },
    }
end

-- Selling more than held: only the held units count, at their share of the proceeds.
local mp, ms = ns.merge(oneFeed(100), { "sale|101|R|1|50|5000000|250000" })
eq(#mp, 0, "an oversold position is dropped")
eq(ms.realized, 100 + (5000000 - 250000) * 40 / 50 - 45000 * 40, "oversell P/L on the held 40")
eq(ms.unrealized, 0, "its unrealized leaves the summary")

-- No cutoff: every record replays.
mp = ns.merge({ positions = {}, summary = {} }, { "buy|5|R|7|3|900" })
eq(#mp, 1, "without through a buy creates a position")
eq(mp[1].held, 3, "held from the replayed buy")
eq(mp[1].avg_cost, 300, "average from the replayed buy")

-- A lost deposit on something never held books nothing; a nil unrealized stays nil.
local f9 = oneFeed(100)
f9.summary.unrealized = nil
local _, s9, d9 = ns.merge(f9, { "deposit|101|R|2|5|3000" })
eq(s9.realized, 100, "a deposit for an unknown item adds nothing")
check(d9 == nil, "and is no change")
check(s9.unrealized == nil, "unknown unrealized stays nil")

-- Importing stores the feed --------------------------------------------------------------

function GetItemInfo(id) return id == 238371 and "Wyrmfish" or nil end
WowFlipLedgerDB = { interface = 120105 }
ns._index = nil
local ok, msg = ns.importText(golden)
check(ok, "import ok: " .. tostring(msg))
eq(msg, "Imported 2 Retail positions.", "import message")
eq(ns.feed(), WowFlipLedgerDB.feed, "the imported feed is the one read")
check(not ns.importText("junk"), "a bad paste is refused")
eq(ns.feed(), WowFlipLedgerDB.feed, "and keeps the last good import")

local imp = lineMap(assert(ns.tooltipLines(238371)))
eq(imp["Held"][2], "40 (avg 4g50s00c)", "imported held line")
eq(imp["Unrealized"][2], "2g40s00c", "imported unrealized")
check(imp["Since import"] == nil, "nothing since the import yet")
eq(ns.rows()[1].cells[1], "Wyrmfish", "names come from the client")
eq(ns.rows()[2].cells[1], "Item #238365", "unknown names fall back to the id")

-- Records after the import are added on top ------------------------------------------------

local through = 1764290000
WowFlipLedgerDB.events = {
    "buy|" .. (through - 10) .. "|R|238371|99|1",     -- already on the site
    "buy|" .. through .. "|R|238371|99|1",            -- at the cutoff: on the site too
    "buy|" .. (through + 1) .. "|R|238371|10|500000", -- 10 at 5g: avg 4g60s
    "sale|" .. (through + 2) .. "|R|238371|20|1100000|55000",
    "deposit|" .. (through + 3) .. "|R|238371|5|3000",
    "expired|" .. (through + 4) .. "|R|238371|5",
    "buy|" .. (through + 5) .. "|R|999|2|1000",
    "sale|" .. (through + 6) .. "|R|12345|1|100|5",  -- never held: ignored
}
local positions, summary, delta = ns.positions()
eq(#positions, 3, "a new item joins the positions")
local wy = ns.index().pos[238371]
eq(wy.held, 30, "held after buy and sale")
eq(wy.avg_cost, 46000, "weighted average")
eq(wy.break_even, math.ceil(46000 / 0.95), "break-even from the new average")
eq(wy.target_sell, math.ceil(46000 * 1.15 / 0.95), "target from the margin")
eq(wy.unrealized, math.floor(30 * 48000 * 0.95 + 0.5) - 1380000, "unrealized at the floor")
eq(wy.status, "underwater", "status recomputed")
eq(wy.delta.bought, 10, "bought since")
eq(wy.delta.sold, 20, "sold since")
eq(wy.delta.realized, 1045000 - 920000 - 3000, "sale P/L less the lost deposit")
eq(summary.realized, 1234567 + 122000, "summary realized")
eq(summary.unrealized, -5000 + (-12000 - 24000), "summary unrealized moves by the change")
eq(delta.bought, 12, "total bought")
eq(ns.index().pos[999].held, 2, "new position held")
eq(ns.index().pos[999].avg_cost, 500, "new position average")
check(ns.index().pos[12345] == nil, "a sale of something never held adds nothing")
eq(ns.deltaText(wy.delta), "+10 bought, 20 sold, 12g20s00c realized", "since-import text")
check(lineMap(ns.tooltipLines(238371))["Since import"] ~= nil, "tooltip says what changed")

local firstMerge = positions
ns.addEvent("sale", through + 100, "R", 238371, 30, 1500000, 75000)
eq(ns.index().pos[238371], nil, "a new record updates the numbers without a reload")
eq(#(ns.positions()), 2, "sold out positions close")
-- 238371 is gone (its 24000 from the site leaves); 238365 untouched; 999 has no floor.
eq(select(2, ns.positions()).unrealized, -5000 - 24000, "a closed position's unrealized leaves the summary")
eq(ns.index().pos[999], firstMerge[3], "only the new record was replayed: same position tables")
local _, fullSummary, fullDelta = ns.merge(WowFlipLedgerDB.feed, WowFlipLedgerDB.events)
local _, incSummary, incDelta = ns.positions()
eq(incSummary.realized, fullSummary.realized, "the resumed merge matches a full one (realized)")
eq(incSummary.unrealized, fullSummary.unrealized, "and unrealized")
eq(incDelta.sold, fullDelta.sold, "and the since-import totals")

texts = {}
ns.refreshPanel()
SlashCmdList["WOWFLIPLEDGER"]("")
WowFlipLedgerFrame._scripts.OnShow()
check(sawText("Data as of"), "panel header with an import")
local sinceLine = false
for _, t in ipairs(texts) do if t:find("Since import: ", 1, true) then sinceLine = true end end
check(sinceLine, "panel says what was added since the import")
SlashCmdList["WOWFLIPLEDGER"]("")

SlashCmdList["WOWFLIPLEDGER"]("import")
check(WowFlipLedgerImport ~= nil and WowFlipLedgerImport:IsShown(), "/wfl import opens the paste box")

-- The Import button: the paste box and button are the newest of their kind.
local box, button = newest.EditBox, newest.Button
check(box and button and button._scripts.OnClick, "paste box and Import button built")
local before = WowFlipLedgerDB.feed
texts = {}
box:SetText(golden)
button._scripts.OnClick()
check(WowFlipLedgerDB.feed ~= before and WowFlipLedgerDB.feed.through == 1764290000, "the button stores the feed")
eq(box:GetText(), "", "and clears the box")
check(has("Imported 2 Retail positions."), "success status")

before = WowFlipLedgerDB.feed
texts = {}
box:SetText("junk")
button._scripts.OnClick()
eq(WowFlipLedgerDB.feed, before, "junk keeps the last feed")
eq(box:GetText(), "junk", "and leaves the paste")
check(sawText("That is not ledger text"), "failure status")

-- History lines: AH seen, last sold, sold and bought averages --------------------------------

reset(nil)
local H = T.now
WowFlipLedgerDB.ahSeen = { [777] = string.format("%d|%d", H - 7200, 12345) }
WowFlipLedgerDB.events = {
    string.format("buy|%d|R|777|10|90000", H - 40 * 86400),
    string.format("buy|%d|R|777|10|110000", H - 86400),
    string.format("sale|%d|R|777|5|60000|3000", H - 35 * 86400),
    string.format("sale|%d|R|777|4|56000|2800", H - 3 * 86400),
    string.format("expired|%d|R|777|1", H - 2 * 86400),
}
local hl = lineMap(assert(ns.tooltipLines(777), "history alone gives lines"))
eq(hl["AH seen"][2], "1g23s45c (2 h ago)", "last AH price and age")
eq(hl["Last sold"][2], "1g40s00c (3 d ago)", "newest sale, gross per unit")
eq(hl["Sold"][2], "9 @ 1g28s89c avg", "all-time sold average")
eq(hl["Sold 30d"][2], "4 @ 1g40s00c avg", "30-day sold average")
eq(hl["Bought"][2], "20 @ 1g00s00c avg", "bought average")
check(hl["Ledger data"] == nil, "no stale line without a ledger entry")

ns.addEvent("sale", H, "R", 777, 1, 20000, 1000)
eq(lineMap(ns.tooltipLines(777))["Last sold"][2], "2g00s00c (just now)", "a new sale shows without a reload")
eq(ns.history(777).sold30, 5, "and counts in the 30 days")

T.now = H + 30 * 86400
eq(ns.history(777).sold30, 1, "the 30-day window moves with the clock")
T.now = H

-- The log is decoded once: a new record is added on top, a trim (a new table) decodes it again.
local L = ns.decoded(WowFlipLedgerDB.events)
local gen = L.gen
ns.addEvent("buy", H, "R", 777, 2, 30000)
eq(ns.history(777).bought, 22, "a new buy is added to the decoded log")
eq(L.gen, gen, "without decoding the old rows again")
eq(L.n, #WowFlipLedgerDB.events, "every row decoded")

local maxEvents, slack = ns.MAX_EVENTS, ns.TRIM_SLACK
ns.MAX_EVENTS, ns.TRIM_SLACK = 3, 0
ns.addEvent("sale", H, "R", 777, 1, 10000, 500)
ns.MAX_EVENTS, ns.TRIM_SLACK = maxEvents, slack
eq(#WowFlipLedgerDB.events, 3, "the log was trimmed")
eq(L.n, 0, "a trim drops the decoded rows of the old log at once")
local trimmed = ns.history(777)
check(ns.decoded(WowFlipLedgerDB.events).gen > gen, "a trimmed log is decoded again")
eq(trimmed.bought, 2, "history counts only the rows left")
eq(trimmed.sold, 2, "both kept sales")
eq(trimmed.sold30, 2, "and its 30-day window")

reset(dofile(FEED_FILE))
WowFlipLedgerDB.ahSeen = { [238371] = string.format("%d|%d", H, 400000) }
local both = lineMap(ns.tooltipLines(238371))
check(both["Held"] ~= nil and both["AH seen"] ~= nil, "ledger and history lines together")
eq(both["Held"][4], "position", "ledger lines are the position group")
eq(both["AH seen"][4], "history", "own records are the history group")
tt = tooltip(); hook(tt, { id = 238371 })
local sub
for i, s in ipairs(tt.lines) do
    if s == "  Your AH history" then sub = i end
end
check(sub ~= nil, "history gets a subheading")
eq(tt.lines[sub + 1], "    AH seen=40g00s00c (just now)", "history lines nest under it")

WowFlipLedgerDB = nil

T.done()
