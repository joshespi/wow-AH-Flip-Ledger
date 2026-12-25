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
T.stubCoins()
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
-- Every font string made, so tests can read a header's color.
local strings = {}

local function mock()
    local o = { _scripts = {}, _shown = false }
    return setmetatable(o, {
        __index = function(t, k)
            if k == "CreateFontString" then
                return function()
                    local fs = mock()
                    strings[#strings + 1] = fs
                    return fs
                end
            elseif k == "CreateTexture" then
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
            elseif k == "SetColorTexture" then
                return function(self, r, g, b, a) self._texture = { r, g, b, a or 1 } end
            elseif k == "SetTextColor" then
                return function(self, r, g, b) self._textColor = { r, g, b } end
            elseif k == "SetFrameStrata" then
                return function(self, strata) self._strata = strata end
            end
            return function(self) return self end
        end,
    })
end

-- Newest frame of each type, so tests can reach unnamed children (edit box, button).
local newest = {}

-- Every frame made, in order, so tests can find the panel's pooled rows.
local frames = {}

function CreateFrame(kind, name)
    local f = mock()
    if name then _G[name] = f end
    newest[kind] = f
    f._kind = kind
    frames[#frames + 1] = f
    return f
end

-- The panel's pooled rows (frames with cells), in order.
local function panelRows()
    local out = {}
    for _, f in ipairs(frames) do
        if rawget(f, "cells") then out[#out + 1] = f end
    end
    return out
end

-- Load the addon the way WoW does: every file gets the addon name and a shared table -----------

local ns = T.load(ADDON_DIR, { "Core.lua", "Recorder.lua", "Vendor.lua", "Prices.lua", "Scan.lua", "Inventory.lua", "Tooltip.lua", "Panel.lua", "Import.lua", "Support.lua", "Alerts.lua" })

local function sameColor(got, name)
    local want = ns.COLOR[name]
    return got ~= nil and got[1] == want[1] and got[2] == want[2] and got[3] == want[3]
end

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
eq(pos[2].colors[5], "red", "a loss is red")
eq(pos[3].colors[5], "gray", "no P/L yet is gray")

-- Zero P/L stays neutral; above typical keeps its amber inside another state's color.
local rowFeed = FEED
reset({ generated_at = T.now, summary = { realized = 0, unrealized = 0 }, positions = {
    { item_id = 238371, held = 1, avg_cost = 100, floor = 105, unrealized = 0, status = "profit", stats_ready = true },
    { item_id = 238365, held = 1, avg_cost = 100, floor = 90, unrealized = -15, status = "underwater", market = "above", stats_ready = true },
} })
local tinted = ns.rows()
eq(tinted[1].colors[5], "white", "zero P/L is neutral")
eq(tinted[2].cells[6], "underwater, " .. ns.colorCode("amber") .. "above typical|r", "above typical stays amber")
eq(ns.colorCode("amber"), "|cffffcc33", "color code from the shared palette")
reset(rowFeed)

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

-- Panel look: stripes, hover, colored figures, gold headers.
local prow = panelRows()
eq(#prow, 3, "one pooled row per position")
eq(prow[1].stripe._texture[4], 0.04, "odd rows are striped")
eq(prow[2].stripe._texture[4], 0, "even rows are plain")
eq(prow[3].stripe._texture[4], 0.04, "stripes alternate")
check(not prow[1].hover:IsShown(), "no hover band at rest")
prow[1]._scripts.OnEnter(prow[1])
check(prow[1].hover:IsShown(), "hover band under the mouse")
prow[1]._scripts.OnLeave(prow[1])
check(not prow[1].hover:IsShown(), "hover band goes with the mouse")
check(sameColor(prow[1].cells[5]._textColor, "green"), "profit cell is green")
check(sameColor(prow[2].cells[5]._textColor, "red"), "loss cell is red")
check(sameColor(prow[3].cells[5]._textColor, "gray"), "unknown P/L is gray")
check(sameColor(prow[2].cells[3]._textColor, "white"), "neutral figures stay white")
local header
for _, fs in ipairs(strings) do
    if fs._text == "Unrealized" then header = fs end
end
check(header and sameColor(header._textColor, "gold"), "column headers are gold")
eq(WowFlipLedgerFrame._strata, "MEDIUM", "the panel stays below its dialogs")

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
eq(#said(SlashCmdList["WOWFLIPLEDGER"], "help"), 3, "/wfl help")
eq(said(SlashCmdList["WOWFLIPLEDGER"], "  STATUS  ")[1], said(SlashCmdList["WOWFLIPLEDGER"], "status")[1], "commands are trimmed and case-insensitive")

local supportButton = newest.Button
eq(supportButton:GetText(), "Support", "ledger panel offers support")
texts = {}
supportButton._scripts.OnClick()
check(WowFlipLedgerSupport:IsShown(), "Support button opens the support window")
check(#ns.SUPPORT_LINKS > 0, "support links listed")
for _, link in ipairs(ns.SUPPORT_LINKS) do
    check(type(link[1]) == "string" and link[1] ~= "" and type(link[2]) == "string" and link[2] ~= "", "support link has a label and value")
    check(has(link[1]), "support window labels " .. tostring(link[1]))
    check(table.concat(texts, "\n"):find(link[2], 1, true) ~= nil, "support window has " .. tostring(link[2]))
end
eq(WowFlipLedgerSupport._strata, "DIALOG", "support window is a dialog")
-- Each value sits in a box that selects itself and undoes typing, so it can only be copied.
local boxes = {}
for _, f in ipairs(frames) do
    if f._kind == "EditBox" then boxes[#boxes + 1] = f end
end
eq(#boxes, #ns.SUPPORT_LINKS, "one copy box per support link")
for i, link in ipairs(ns.SUPPORT_LINKS) do
    local box = boxes[i]
    eq(box:GetText(), link[2], "copy box holds " .. link[1])
    box:SetText("typed")
    box._scripts.OnTextChanged(box, true)
    eq(box:GetText(), link[2], "typing into the " .. link[1] .. " box restores it")
end
WowFlipLedgerSupport:Hide()
SlashCmdList["WOWFLIPLEDGER"]("support")
check(WowFlipLedgerSupport:IsShown(), "/wfl support opens the support window")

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
local fx = feed.expiries[238371]
check(fx and fx.since == 3 and fx.total == 5 and fx.last_expired_at == 1764280000 and fx.sold, "expiry counts of a held item")
fx = feed.expiries[801]
check(fx and fx.since == 2 and fx.total == 2 and fx.last_expired_at == 1764250000 and not fx.sold, "expiry counts of a never sold item")
check(feed.expiries[238365] == nil, "no entry, no counts")
check(feed.expiries[238360] == nil, "a tracked item's total 0 is no counts")
eq(feed.saved_at, 1764289000, "meta entry: saved_at")
check(feed.tsm_from == 1764000000 and feed.tsm_to == 1764200000, "meta entry: TSM span")
eq(feed.cost[238371], 1800000, "exact cost basis")
eq(feed.cost[238365], 8401, "exact cost basis, not the rounded average")
check(feed.tracked[238371] and feed.tracked[238365] and feed.tracked[238360], "tracked items")
check(not feed.tracked[801], "an expiry-only item is not tracked")

-- The released 1.2.0 parser, verbatim: it must accept the new line and leave the expiry entries inert.
local function oldParseImport(s, interface)
    local split, adler32, gameOf, GAME_LABEL = ns.split, ns.adler32, ns.gameOf, ns.GAME_LABEL
    local STATUS = { p = "profit", u = "underwater" }
    local MARKET = { b = "below", a = "above" }
    local function num(v)
        if v == nil or v == "" then
            return nil
        end
        return tonumber(v)
    end

    s = tostring(s or ""):gsub("%s", "")
    local body, sum = s:match("^(WFL%d+:.*):(%x+)$")
    if not body then
        return nil, "That is not ledger text. Copy it again from the site (Send to addon)."
    end
    if adler32(body) ~= sum:lower() then
        return nil, "The text is cut off or changed. Copy it again from the site."
    end

    local f = split(body, ":")
    if f[1] ~= "WFL1" or #f ~= 12 then
        return nil, "This text is from a newer version of the site. Update the addon."
    end

    local here = gameOf(interface)
    if not GAME_LABEL[f[2]] then
        return nil, "This text names an unknown game."
    elseif here and here ~= f[2] then
        return nil, "This text is for " .. GAME_LABEL[f[2]] .. " and this is " .. GAME_LABEL[here] .. ". Switch game on the site and copy again."
    end

    local feed = {
        game = f[2],
        generated_at = num(f[3]),
        through = num(f[4]),
        prices_at = num(f[5]),
        prices_stale = f[6] == "1",
        margin = num(f[7]) or 0,
        summary = { realized = num(f[8]) or 0, unrealized = num(f[9]), stock_at_floor = num(f[10]) },
        truncated = f[11] == "1",
        positions = {},
    }

    if f[12] ~= "" then
        for _, entry in ipairs(split(f[12], ";")) do
            local p = split(entry, ",")
            local id = num(p[1])
            if not id or #p ~= 12 then
                return nil, "The text is damaged. Copy it again from the site."
            end
            feed.positions[#feed.positions + 1] = {
                item_id = id,
                held = num(p[2]) or 0,
                avg_cost = num(p[3]),
                break_even = num(p[4]),
                target_sell = num(p[5]),
                floor = num(p[6]),
                recent = num(p[7]),
                typical = num(p[8]),
                unrealized = num(p[9]),
                status = STATUS[p[10]],
                market = MARKET[p[11]],
                stats_ready = p[12] == "1",
            }
        end
    end

    return feed
end

local old, oldErr = oldParseImport(golden, 120105)
check(old ~= nil, "the 1.2.0 parser accepts the new line: " .. tostring(oldErr))
eq(#old.positions, 7, "1.2.0 sees the meta and item entries as five more positions")
check(old.positions[3].item_id == 0 and old.positions[3].held == 0, "the meta entry: id 0, nothing held")
for i = 4, 7 do
    check(old.positions[i].item_id < 0 and old.positions[i].held == 0, "item entry " .. i .. ": negative id, nothing held")
end
-- 1.2.0's merge is the current ns.merge (unchanged since): records after through on the held item
-- and on an expiry-only item, including a lost deposit, give the same result either way.
local after = {
    "buy|1764295000|R|801|2|10000",
    "sale|1764295100|R|238371|5|300000|15000",
    "deposit|1764295200|R|801|1|500",
    "deposit|1764295300|R|238365|1|700",
}
local op, osum = ns.merge(old, after)
local np, nsum = ns.merge(feed, after)
eq(#op, #np, "1.2.0 shows the same positions")
for i, p in ipairs(np) do
    check(op[i].item_id == p.item_id and op[i].held == p.held and op[i].avg_cost == p.avg_cost, "same position " .. p.item_id)
end
eq(osum.realized, nsum.realized, "same realized")
eq(osum.unrealized, nsum.unrealized, "same unrealized")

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
_, why = ns.parseImport(signed((goldenBody:gsub("%-801,,2,2,", "-801,,x,2,"))), 120105)
check(why and why:find("damaged"), "an expiry entry without its count is refused: " .. tostring(why))
local fewer = goldenBody:gsub(":[^:]*$", "")
_, why = ns.parseImport(signed(fewer), 120105)
check(why and why:find("damaged"), "11 fields are refused: " .. tostring(why))

-- A later site may add fields and position entries; this version ignores them.
local wider = goldenBody:gsub(",p,b,1;", ",p,b,1,extra;") .. ":later"
check(wider ~= goldenBody .. ":later", "wider position built")
local wide, wideErr = ns.parseImport(signed(wider), 120105)
check(wide ~= nil, "extra fields and entries are ignored: " .. tostring(wideErr))
eq(#wide.positions, #feed.positions, "same positions from the wider text")
eq(wide.positions[1].stats_ready, feed.positions[1].stats_ready, "12th entry still read")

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

-- A deposit on an item the site tracks books even with nothing held (the site books it too).
f9.tracked = { [2] = true }
_, s9, d9 = ns.merge(f9, { "deposit|101|R|2|5|3000", "deposit|102|R|3|5|700" })
eq(s9.realized, 100 - 3000, "a tracked item's deposit counts, an untracked one's does not")
eq(d9.realized, -3000, "and is the change")

-- The exact cost basis, not the rounded average, prices a sale.
local fc = oneFeed(100)
fc.positions[1].held, fc.positions[1].avg_cost, fc.cost = 7, 1200, { [1] = 8401 }
_, ms = ns.merge(fc, { "sale|101|R|1|7|20000|1000" })
eq(ms.realized, 100 + 19000 - 8401, "sale P/L from the exact cost")
fc.cost = nil
_, ms = ns.merge(fc, { "sale|101|R|1|7|20000|1000" })
eq(ms.realized, 100 + 19000 - 8400, "an old feed: cost from the average")

-- Merge cutoff by record number --------------------------------------------------------------
-- A mail collected after the upload is back-dated (often before through); records added after the
-- save the upload held replay whatever their time.
do
    local thr = 1000
    local function seqFeed(savedAt, from, to)
        local f = oneFeed(thr)
        f.saved_at, f.tsm_from, f.tsm_to, f.tracked = savedAt, from, to, { [1] = true }
        return f
    end
    WowFlipLedgerDB = { interface = 120105, events = { "sale|900|R|1|1|10000|500" } } -- before 1.5.0
    ns.db()
    eq(ns.seqAt(WowFlipLedgerDB, 1), 0, "a row from before record numbers is 0")
    ns.addEvent("sale", 950, "R", 1, 1, 20000, 1000)  -- uploaded
    WowFlipLedgerDB.saves = { "5000|1" }              -- the file saved at 5000 held records up to 1
    ns.addEvent("sale", 960, "R", 1, 1, 40000, 2000)  -- collected after the upload, back-dated
    ns.addEvent("sale", 1100, "R", 1, 1, 80000, 4000) -- after through
    local d = WowFlipLedgerDB
    check(ns.seqAt(d, 2) == 1 and ns.seqAt(d, 3) == 2 and ns.seqAt(d, 4) == 3, "record numbers follow ns.addEvent")
    local unit = 45000

    _, ms = ns.merge(seqFeed(5000), d.events)
    eq(ms.realized, 100 + 38000 - unit + 76000 - unit, "back-dated mail after the save replays; uploaded ones do not")
    _, ms = ns.merge(seqFeed(nil), d.events)
    eq(ms.realized, 100 + 76000 - unit, "an import without meta: after through only")
    _, ms = ns.merge(seqFeed(4999), d.events)
    eq(ms.realized, 100 + 76000 - unit, "no save at or before saved_at: after through only")
    d.saves = { "4000|0", "5000|1", "6000|2" }
    _, ms = ns.merge(seqFeed(5500), d.events)
    eq(ms.realized, 100 + 38000 - unit + 76000 - unit, "the newest save at or before saved_at counts")
    _, ms = ns.merge(seqFeed(5000, 955, 965), d.events)
    eq(ms.realized, 100 + 76000 - unit, "inside the TSM span the site keeps TSM's copy")
    ns.addEvent("deposit", 958, "R", 1, 1, 300)
    _, ms = ns.merge(seqFeed(5000, 955, 965), d.events)
    eq(ms.realized, 100 + 76000 - unit - 300, "a deposit inside the TSM span still replays (TSM has none)")
    _, ms = ns.merge(seqFeed(5000), { "sale|960|R|1|1|40000|2000" })
    eq(ms.realized, 100, "another log than the saved one has no record numbers: through only")

    -- A log changed behind ns.addEvent's back: every row is legacy until the next record.
    d.events = { "sale|960|R|1|1|40000|2000" }
    eq(ns.seqAt(d, 1), 0, "a replaced log reads as legacy")
    _, ms = ns.merge(seqFeed(5000), d.events)
    eq(ms.realized, 100, "so the time rule decides")
    ns.addEvent("sale", 970, "R", 1, 1, 40000, 2000)
    eq(ns.seqAt(d, 1), 0, "still legacy after a new record")
    eq(ns.seqAt(d, 2), 5, "the new record continues the count")

    -- ns.cutoff is kept per feed until d.saves changes: a save appended, or the cap dropping the
    -- oldest row (same length, new last row), gives a fresh cutoff.
    local f = seqFeed(5500)
    d.saves = { "5000|1" }
    local c1 = ns.cutoff(f)
    eq(c1.seq, 1, "the save at or before saved_at")
    eq(ns.cutoff(f), c1, "asked again: the kept cutoff")
    d.saves[#d.saves + 1] = "5400|3"
    local c2 = ns.cutoff(f)
    eq(c2.seq, 3, "a save appended to d.saves gives a fresh cutoff")
    check(c2.key ~= c1.key, "with a new key")
    table.remove(d.saves, 1)
    d.saves[#d.saves + 1] = "5450|4"
    eq(ns.cutoff(f).seq, 4, "the cap replacing a row at the same length gives a fresh cutoff too")
end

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

-- The Windows app's file (WowFlipLedger_Sync) at login --------------------------------------

do
    -- The golden text with another generated_at, signed again.
    local function text(at)
        local body = golden:match("^(.*):%x+$"):gsub("^(WFL1:%a+:)%d+", "%1" .. at)
        return body .. ":" .. ns.adler32(body)
    end
    local function login(data)
        WowFlipLedger_SyncData = data
        ns.importSync()
        check(WowFlipLedger_SyncData == nil, "the text is not kept twice")
        return ns.feed()
    end
    local pasted = ns.feed()
    local at = pasted.generated_at

    eq(login(nil), pasted, "no sync file: the import stays")
    eq(login(text(at - 1)), pasted, "an older file does not replace a newer paste")
    eq(login(text(at)), pasted, "nor does the same one")
    eq(login(text(at + 9):gsub("%d$", "x")), pasted, "nor a damaged one")
    eq(login(text(at + 9):sub(1, 40)), pasted, "nor a cut-off one")
    eq(login((text(at + 9):gsub("retail", "forever"))), pasted, "nor another game's")
    eq(login({}), pasted, "nor something that is not text")
    eq(login(text(at + 9)).generated_at, at + 9, "a newer file is used")
    WowFlipLedgerDB.feed = nil
    ns._index = nil
    eq(login(text(at)).generated_at, at, "and so is the first one ever")
    WowFlipLedgerDB.feed = pasted
    ns._index = nil
end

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
eq(WowFlipLedgerImport._strata, "DIALOG", "the paste box is a dialog")
local special = table.concat(UISpecialFrames, " ")
for _, name in ipairs({ "WowFlipLedgerFrame", "WowFlipLedgerSupport", "WowFlipLedgerImport" }) do
    check(special:find(name, 1, true) ~= nil, name .. " closes on Escape")
end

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

-- Expired count: auctions (records), not units; since the newest sale by time, not log order.
reset(nil)
WowFlipLedgerDB.events = {
    string.format("expired|%d|R|801|1", H - 5 * 86400),
    string.format("expired|%d|R|801|1", H - 4 * 86400),
    string.format("expired|%d|R|801|1", H - 2 * 86400),
    string.format("cancelled|%d|R|801|1", H - 86400),
}
local ex = lineMap(assert(ns.tooltipLines(801), "expiries alone give lines"))
eq(ex["Expired"][2], "3×, never sold (last 2 d ago)", "gear with three expiries, cancels not counted")
eq(ex["Expired"][3], "amber", "three or more is amber")
check(ex["Expired all time"] == nil, "all-time line only when it differs")
check(ex["Sold"] == nil and ex["Bought"] == nil, "no trade lines for an expiry-only item")

ns.addEvent("sale", H - 86400, "R", 801, 1, 50000, 2500)
check(lineMap(ns.tooltipLines(801))["Expired"] == nil, "a later sale resets the count")
eq(ns.history(801).expired, 3, "all-time count kept")

-- A mail taken later but back-dated before the sale: logged after it, counted before it.
ns.addEvent("expired", H - 3 * 86400, "R", 801, 1)
check(lineMap(ns.tooltipLines(801))["Expired"] == nil, "back-dated expiry before the sale not counted")
ns.addEvent("expired", H - 3600, "R", 801, 1)
ex = lineMap(ns.tooltipLines(801))
eq(ex["Expired"][2], "1× since last sale (last 1 h ago)", "expiry after the sale counts")
eq(ex["Expired"][3], "white", "under three is white")
eq(ex["Expired all time"][2], "5×", "all-time count when it differs")
eq(ex["Expired all time"][3], "gray", "in gray")

-- A sale older than the newest expiry does not reset (it arrives later in log order).
ns.addEvent("sale", H - 2 * 3600, "R", 801, 1, 50000, 2500)
eq(ns.history(801).expiredSince, 1, "older sale leaves the count")

-- Back-dated mail in any order: only expiries after the newest sale count.
reset(nil)
WowFlipLedgerDB.events = {
    string.format("expired|%d|R|808|1", H - 3600),
    string.format("expired|%d|R|808|1", H - 3 * 3600),
    string.format("sale|%d|R|808|1|50000|2500", H - 2 * 3600),
}
eq(ns.history(808).expiredSince, 1, "an expiry logged before an older sale is not counted")
eq(ns.history(808).expired, 2, "all time counts both")
check(ns.tooltipLines(802) == nil, "item with no records has no lines")

-- Imported expiries (the site's, up to through) plus own records after through.
local TH = H - 10 * 86400
local function importFeed(entries)
    local body = string.format("WFL1:retail:%d:%d::0:0:0:::0:%s", H, TH, entries)
    return assert(ns.parseImport(body .. ":" .. ns.adler32(body), 120105))
end
reset(importFeed("-801,,3,5,86400,1,,,,,,;-805,,2,2,172800,,,,,,,;-806,,1,1,3600,,,,,,,"))
WowFlipLedgerDB.events = {
    string.format("expired|%d|R|801|1", TH - 86400),
    string.format("expired|%d|R|805|1", TH),
    string.format("expired|%d|R|807|1", TH - 3600),
}
ex = lineMap(assert(ns.tooltipLines(801)))
eq(ex["Expired"][2], "3× since last sale (last 11 d ago)", "imported count, own record before through not added")
eq(ex["Expired"][3], "amber", "imported three is amber")
eq(ex["Expired all time"][2], "5×", "imported all-time count")
eq(lineMap(ns.tooltipLines(805))["Expired"][2], "2×, never sold (last 12 d ago)", "own record at through not added")
ex = lineMap(assert(ns.tooltipLines(806), "an imported count alone gives lines"))
eq(ex["Expired"][2], "1×, never sold (last 10 d ago)", "import-only item")
eq(ex["Expired"][3], "white", "under three is white")
eq(lineMap(ns.tooltipLines(807))["Expired"][2], "1×, never sold (last 10 d ago)", "an item the import does not name keeps its own count")

ns.addEvent("expired", H - 3600, "R", 801, 1)
ex = lineMap(ns.tooltipLines(801))
eq(ex["Expired"][2], "4× since last sale (last 1 h ago)", "own expiry after through adds on")
eq(ex["Expired all time"][2], "6×", "and to the all-time count")
ns.addEvent("sale", H - 1800, "R", 801, 1, 50000, 2500)
check(lineMap(ns.tooltipLines(801))["Expired"] == nil, "own sale after through resets the imported count")
ns.addEvent("expired", H - 60, "R", 801, 1)
ex = lineMap(ns.tooltipLines(801))
eq(ex["Expired"][2], "1× since last sale (last just now)", "counting starts again after it")
eq(ex["Expired all time"][2], "7×", "all time keeps everything")
ns.addEvent("sale", H - 600, "R", 805, 1, 50000, 2500)
check(lineMap(ns.tooltipLines(805))["Expired"] == nil, "a first own sale after through resets a never-sold item")

-- With a meta entry and a save before it: a back-dated expiry collected after that save adds on,
-- one the uploaded file held does not; ns.positions replays the back-dated sale too.
do
    local SAVED = H - 5 * 86400
    reset(importFeed("801,4,1000,,,,,,,,,0;0,," .. SAVED .. ",,,,,,,,,;-801,,3,5,86400,1,4000,1,,,,"))
    eq(WowFlipLedgerDB.feed.saved_at, SAVED, "meta entry read")
    ns.addEvent("expired", TH - 7200, "R", 801, 1)  -- in the uploaded file
    WowFlipLedgerDB.saves = { string.format("%d|%d", SAVED - 60, WowFlipLedgerDB.seq) }
    ns.addEvent("expired", TH - 3600, "R", 801, 1)  -- collected after the upload, back-dated
    ex = lineMap(assert(ns.tooltipLines(801)))
    eq(ex["Expired"][2], "4× since last sale (last 10 d ago)", "the back-dated expiry adds on, the uploaded one does not")
    eq(ex["Expired all time"][2], "6×", "to the all-time count too")

    -- A re-import with the same saved_at (so the same save) but a TSM span over the back-dated
    -- expiry: the tooltip counts are rebuilt, not kept from the last feed.
    local plainFeed = WowFlipLedgerDB.feed
    local spanned = importFeed("801,4,1000,,,,,,,,,0;0,," .. SAVED .. "," .. (TH - 4000) .. "," .. (TH - 3000) .. ",,,,,,,;-801,,3,5,86400,1,4000,1,,,,")
    eq(spanned.tsm_from, TH - 4000, "span read")
    eq(ns.cutoff(spanned).seq, ns.cutoff(plainFeed).seq, "same save as before")
    WowFlipLedgerDB.feed = spanned
    ns._index = nil
    ex = lineMap(assert(ns.tooltipLines(801)))
    eq(ex["Expired"][2], "3× since last sale (last 11 d ago)", "inside the new TSM span the back-dated expiry no longer adds on")
    eq(ex["Expired all time"][2], "5×", "nor to the all-time count")
    WowFlipLedgerDB.feed = plainFeed
    ns._index = nil
    eq(lineMap(ns.tooltipLines(801))["Expired"][2], "4× since last sale (last 10 d ago)", "back to the old feed: it adds on again")
    ns.addEvent("sale", TH - 1800, "R", 801, 1, 3000, 150)
    local pos = ns.index().pos[801]
    eq(pos.held, 3, "the back-dated sale replays")
    eq(pos.delta.realized, 2850 - 1000, "at the exact cost")
end

-- A feed stored before this addon version has no expiries: own records alone, as before.
local plain = importFeed("")
plain.expiries = nil
reset(plain)
WowFlipLedgerDB.events = { string.format("expired|%d|R|801|1", TH - 86400) }
eq(lineMap(ns.tooltipLines(801))["Expired"][2], "1×, never sold (last 11 d ago)", "no imported counts: own records count")

-- Sold range: per unit, gross, all time.
reset(nil)
WowFlipLedgerDB.events = {
    string.format("sale|%d|R|803|2|30000|1500", H - 3 * 86400),
    string.format("sale|%d|R|803|1|20000|1000", H - 2 * 86400),
    string.format("sale|%d|R|803|1|10000|500", H - 86400),
}
local sr = lineMap(ns.tooltipLines(803))
eq(sr["Sold range"][2], "1g00s00c – 2g00s00c", "low and high per unit")
eq(sr["Sold"][2], "4 @ 1g50s00c avg", "units-weighted average kept")
eq(ns.history(803).soldLowAt, H - 86400, "time of the low")
eq(ns.history(803).soldHighAt, H - 2 * 86400, "time of the high")

reset(nil)
WowFlipLedgerDB.events = { string.format("sale|%d|R|804|1|20000|1000", H - 86400) }
check(lineMap(ns.tooltipLines(804))["Sold range"] == nil, "one sale has no range")
ns.addEvent("sale", H, "R", 804, 2, 40000, 2000)
check(lineMap(ns.tooltipLines(804))["Sold range"] == nil, "equal unit prices have no range")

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
