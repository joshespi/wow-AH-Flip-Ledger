-- Shared helpers. The ledger comes from the site as text pasted into /wfl import (stored in
-- WowFlipLedgerDB.feed).
-- Records the addon made after the import are replayed on top (ns.positions).
local ADDON, ns = ...

ns.HOUR = 3600
ns.DAY = 86400
ns.STALE_AFTER = ns.DAY
-- The auction house's cut of a sale; Money::AH_CUT on the site.
ns.AH_CUT = 0.05

-- Rounds to a whole number; non-numbers are 0.
function ns.whole(n)
    return math.floor((tonumber(n) or 0) + 0.5)
end

ns.COLOR = {
    green = { 0.3, 1, 0.3 },
    red = { 1, 0.3, 0.3 },
    amber = { 1, 0.8, 0.2 },
    gray = { 0.7, 0.7, 0.7 },
    blue = { 0.4, 0.8, 1 },
    white = { 1, 1, 1 },
    gold = { 1, 0.82, 0 },
    label = { 0.85, 0.85, 0.85 },
    subhead = { 0.85, 0.72, 0.35 },
}

-- The color for a name, white when unknown.
function ns.color(name)
    return ns.COLOR[name] or ns.COLOR.white
end

function ns.setColor(fs, name)
    local c = ns.color(name)
    fs:SetTextColor(c[1], c[2], c[3])
end

-- A closable window; a plain frame with its own close button if the stock template is ever gone.
function ns.newFrame(name)
    local ok, f = pcall(CreateFrame, "Frame", name, UIParent, "BasicFrameTemplateWithInset")
    if ok and f then
        return f
    end

    f = CreateFrame("Frame", name, UIParent, "BackdropTemplate")
    f:SetBackdrop({ bgFile = "Interface\\DialogFrame\\UI-DialogBox-Background", edgeFile = "Interface\\DialogFrame\\UI-DialogBox-Border", edgeSize = 16, insets = { left = 4, right = 4, top = 4, bottom = 4 } })
    local close = CreateFrame("Button", nil, f, "UIPanelCloseButton")
    close:SetPoint("TOPRIGHT", -2, -2)
    return f
end

-- A hidden, centered window that Escape closes, and `body`, the child everything is drawn on: text
-- placed on the window itself is hidden behind the template's inset, a child frame too.
-- opts: drag (movable by dragging), strata (default DIALOG). Returns frame, body.
function ns.newDialog(name, w, h, title, opts)
    opts = opts or {}
    local f = ns.newFrame(name)
    f:SetSize(w, h)
    f:SetPoint("CENTER")
    f:SetFrameStrata(opts.strata or "DIALOG")
    if opts.drag then
        f:SetMovable(true)
        f:EnableMouse(true)
        f:RegisterForDrag("LeftButton")
        f:SetScript("OnDragStart", f.StartMoving)
        f:SetScript("OnDragStop", f.StopMovingOrSizing)
    end
    f:Hide()
    tinsert(UISpecialFrames, name)

    local body = CreateFrame("Frame", nil, f)
    body:SetAllPoints(f)
    body:SetFrameLevel(f:GetFrameLevel() + 5)

    local t = body:CreateFontString(nil, "OVERLAY", "GameFontNormal")
    t:SetPoint("TOPLEFT", 12, -6)
    t:SetText(title)
    return f, body
end

-- "|cffrrggbb" for a color name, to tint part of a string.
function ns.colorCode(name)
    local c = ns.color(name)
    return string.format("|cff%02x%02x%02x", ns.whole(c[1] * 255), ns.whole(c[2] * 255), ns.whole(c[3] * 255))
end

-- Item names come from the server; keep a stray "|" from being read as a chat escape code.
function ns.esc(s)
    return (tostring(s):gsub("|", "||"))
end

local coinText = (C_CurrencyInfo and C_CurrencyInfo.GetCoinTextureString) or GetCoinTextureString

-- Copper to a coin string; nil (no data) is a dash.
function ns.money(copper)
    if copper == nil then
        return "-"
    end

    local n = math.floor(math.abs(copper) + 0.5)
    local text
    if coinText then
        text = coinText(n)
    else
        text = string.format("%dg %ds %dc", math.floor(n / 10000), math.floor(n / 100) % 100, n % 100)
    end

    return copper < 0 and ("-" .. text) or text
end

function ns.feed()
    local d = WowFlipLedgerDB
    if type(d) == "table" and type(d.feed) == "table" then
        return d.feed
    end
end

-- The client's name for an item, or nil while it doesn't know it.
function ns.clientItemName(id)
    return (C_Item and C_Item.GetItemNameByID and C_Item.GetItemNameByID(id)) or (GetItemInfo and (GetItemInfo(id)))
end

-- The client's name for an item, "Item #id" when unknown; imported positions carry ids only.
function ns.itemName(id)
    return ns.clientItemName(id) or ("Item #" .. tostring(id))
end

-- This client's interface number (120105 retail, 16001 Forever, 11509 Classic Era), or nil.
function ns.interface()
    local _, _, _, toc = (GetBuildInfo or function() end)()
    return tonumber(toc)
end

-- Auction houses --------------------------------------------------------------------------------
-- Forever and Classic have three per realm; a market is realm + house. "" is an unknown house, and
-- the only one on Retail. The codes are the site's too (Support\AuctionHouse).

ns.HOUSES = { a = "Alliance", h = "Horde", n = "Neutral" }
ns.HOUSE_ORDER = { "a", "h", "n", "" }

-- Every client but Retail (six-digit interface numbers) has separate houses.
function ns.hasHouses()
    local toc = ns.interface()
    return toc ~= nil and toc < 100000
end

local FACTION_HOUSE = { Alliance = "a", Horde = "h", Neutral = "n" }

-- Zones of Booty Bay, Gadgetzan and Everlook: the towns have no map of their own, and no other
-- auction house stands in these zones. Unverified in game.
local GOBLIN_ZONES = {
    [1434] = true, [1446] = true, [1452] = true, -- Classic map ids: Stranglethorn, Tanaris, Winterspring
    [210] = true, [71] = true, [83] = true, -- the same zones where a client uses the retail map ids
}

local house, visited = "", ""

-- What a goblin auctioneer answers to UnitFactionGroup is unverified, so the zone wins over it.
-- No answer is unknown, never a guess: a stored record's house is not corrected later.
local function readHouse()
    if not ns.hasHouses() then
        return ""
    end
    local map = C_Map and C_Map.GetBestMapForUnit and C_Map.GetBestMapForUnit("player")
    if map and GOBLIN_ZONES[map] then
        return "n"
    end
    if not UnitFactionGroup then
        return ""
    end
    return FACTION_HOUSE[UnitFactionGroup("npc") or ""] or ""
end

-- The open auction house's code, "" when none is open or it is unknown.
function ns.house()
    return house
end

-- The house search and browse results came from: the last one opened, as results can arrive just
-- after it closed.
function ns.resultsHouse()
    return visited
end

-- Import string ---------------------------------------------------------------------------------
-- Made by the site's AddonImportString; keep the two in step.

local GAME_LABEL = { retail = "Retail", forever = "Forever", classic = "Classic" }
ns.GAME_LABEL = GAME_LABEL

-- Mirrors Game::fromInterface(): nil for a number we can't place (never refuses then).
function ns.gameOf(interface)
    local i = tonumber(interface)
    if not i then
        return nil
    elseif i >= 100000 and i < 1000000 then
        return "retail"
    elseif i >= 16000 and i < 16100 then
        return "forever"
    elseif (i >= 10000 and i < 16000) or (i >= 20000 and i < 100000) then
        return "classic"
    end
end

function ns.adler32(s)
    local a, b = 1, 0
    for i = 1, #s do
        a = (a + s:byte(i)) % 65521
        b = (b + a) % 65521
    end
    return string.format("%08x", b * 65536 + a)
end

-- Fields of a `kind|time|...` record (or any sep that is not a pattern character).
function ns.split(s, sep)
    local out = {}
    for part in (s .. sep):gmatch("(.-)" .. sep) do
        out[#out + 1] = part
    end
    return out
end
local split = ns.split

-- The leading time of a "time|..." row (d.prices, d.gold, d.ahSeen), or nil.
function ns.rowTime(s)
    return tonumber(s:match("^(%d+)|"))
end

local function num(s)
    if s == nil or s == "" then
        return nil
    end
    return tonumber(s)
end

-- The record log, decoded once ---------------------------------------------------------------
-- d.events rows (`kind|time|realm|item|qty|a|b`, then the house when known) as parallel arrays,
-- shared by ns.merge and ns.history. The log only grows at its end (ns.addEvent); a trim replaces
-- the table, so a new table, or one shorter than what was decoded, is decoded again in full and
-- bumps `gen`. `seq` is each row's record number (ns.seqAt), 0 when unknown.
local log = { events = nil, gen = 0, n = 0, kind = {}, t = {}, id = {}, qty = {}, a = {}, b = {}, house = {}, seq = {} }

-- The house's field, one past the kind's own.
local HOUSE_FIELD = { expired = 6, cancelled = 6, buy = 7, deposit = 7, sale = 8 }

-- Drops the decoded rows when a trim replaced d.events, so the old log is not kept until next use.
function ns.forgetDecoded()
    log.events, log.n = nil, 0
    log.kind, log.t, log.id, log.qty, log.a, log.b, log.house, log.seq = {}, {}, {}, {}, {}, {}, {}, {}
end

-- Record numbers, kept beside the log so no record changes shape (the site and 1.2.0 read them):
-- d.seq counts the records ns.addEvent added (a trim never lowers it), so the newest row is d.seq,
-- the one before d.seq - 1 and so on, down to the first d.seqLegacy rows, which are 0 (in the log
-- before 1.5.0). d.seqRows is #d.events as ns.addEvent left it: rows changed behind its back make
-- the whole log legacy again (ns.seqSync). 0 means "on the site if at or before through".
function ns.seqSync(d)
    if d.seq == nil or d.seqRows ~= #d.events then
        d.seq = d.seq or 0
        d.seqLegacy, d.seqRows = #d.events, #d.events
    end
end

-- Row i's record number in d.events, or 0.
function ns.seqAt(d, i)
    if type(d) ~= "table" or not d.seq or d.seqRows ~= #d.events or i <= (d.seqLegacy or 0) then
        return 0
    end
    return d.seq - (#d.events - i)
end

function ns.decoded(events)
    if log.events ~= events or log.n > #events then
        ns.forgetDecoded()
        log.events, log.gen = events, log.gen + 1
    end
    local d = WowFlipLedgerDB
    -- ns.seqAt, worked out once for the whole loop.
    local numbered = type(d) == "table" and d.events == events and d.seq and d.seqRows == #events
    local base, legacy = numbered and d.seq - #events, numbered and (d.seqLegacy or 0)
    for i = log.n + 1, #events do
        local e = split(events[i], "|")
        log.kind[i], log.t[i], log.id[i] = e[1], num(e[2]), num(e[4])
        log.qty[i], log.a[i], log.b[i] = num(e[5]) or 0, num(e[6]) or 0, num(e[7]) or 0
        local h = e[HOUSE_FIELD[e[1]]]
        log.house[i] = ns.HOUSES[h] and h or ""
        log.seq[i] = (numbered and i > legacy) and base + i or 0
    end
    log.n = #events
    return log
end

-- Which own records the imported feed does not hold yet. Today's rule: those after through. With a
-- meta entry (saved_at) and a save of this log at or before it (d.saves, "time|seq" at each
-- logout), also every record added after that save, whatever its time: a mail collected after the
-- upload is back-dated, often before through. Records inside the TSM span are left out of that
-- second rule (the site keeps TSM's copy), deposits excepted (TSM has none).

-- A d.saves row ("time|seq") as two numbers, or nil.
function ns.saveRow(s)
    local t, n = tostring(s):match("^(%d+)|(%d+)$")
    if t then
        return tonumber(t), tonumber(n)
    end
end

local function savedSeq(feed)
    local d = WowFlipLedgerDB
    if not (feed.saved_at and type(d) == "table" and type(d.saves) == "table") then
        return nil
    end
    local seq
    for _, s in ipairs(d.saves) do
        local t, n = ns.saveRow(s)
        if t and t <= feed.saved_at then
            seq = n
        end
    end
    return seq
end

-- Kept until the feed or d.saves changes: ns.history asks on every tooltip.
local lastCut = {}

function ns.cutoff(feed)
    local d = WowFlipLedgerDB
    local saves = type(d) == "table" and type(d.saves) == "table" and d.saves or {}
    if lastCut.feed == feed and lastCut.saves == saves and lastCut.n == #saves and lastCut.last == saves[#saves] then
        return lastCut.c
    end
    local c = { through = feed.through or 0, seq = savedSeq(feed), from = feed.tsm_from, to = feed.tsm_to }
    c.key = table.concat({ c.through, tostring(c.seq), tostring(c.from), tostring(c.to) }, ":")
    lastCut = { feed = feed, saves = saves, n = #saves, last = saves[#saves], c = c }
    return c
end

-- Whether decoded row i (its time known) is not in the feed.
function ns.after(c, L, i)
    local t = L.t[i]
    if t > c.through then
        return true
    elseif not c.seq or L.seq[i] <= c.seq then
        return false
    end
    return L.kind[i] == "deposit" or not (c.from and c.to and t >= c.from and t <= c.to)
end

local STATUS = { p = "profit", u = "underwater" }
local MARKET = { b = "below", a = "above" }

-- Text from the site to a feed table, or nil and a message. interface is this client's (d.interface).
function ns.parseImport(s, interface)
    s = tostring(s or ""):gsub("%s", "")
    local body, sum = s:match("^(WFL%d+:.*):(%x+)$")
    if not body then
        return nil, "That is not ledger text. Copy it again from the site (Send to addon)."
    end
    if ns.adler32(body) ~= sum:lower() then
        return nil, "The text is cut off or changed. Copy it again from the site."
    end

    -- Fields and position entries past the 12th are ignored, so a later site can add some.
    local f = split(body, ":")
    if f[1] ~= "WFL1" then
        return nil, "This text is from a newer version of the site. Update the addon."
    elseif #f < 12 then
        return nil, "The text is damaged. Copy it again from the site."
    end

    local here = ns.gameOf(interface)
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
        expiries = {},
        cost = {},
        tracked = {},
    }

    if f[12] ~= "" then
        for _, entry in ipairs(split(f[12], ";")) do
            local p = split(entry, ",")
            local id = num(p[1])
            if not id or #p < 12 then
                return nil, "The text is damaged. Copy it again from the site."
            end
            -- A negative id is an item's expiry counts up to through, the exact cost basis and
            -- whether the site tracks it: -id,,since,total,ago,sold,cost,tracked (total 0 = no
            -- expiry counts). Id 0 is the meta entry: 0,,saved_at,tsm_from,tsm_to. 1.2.0 reads
            -- both as held-0 positions it never shows.
            if id < 0 then
                local since, total, ago = num(p[3]), num(p[4]), num(p[5])
                if not (since and total and ago and feed.through) then
                    return nil, "The text is damaged. Copy it again from the site."
                end
                if total > 0 then
                    feed.expiries[-id] = { since = since, total = total, last_expired_at = feed.through - ago, sold = p[6] == "1" }
                end
                feed.cost[-id] = num(p[7])
                feed.tracked[-id] = p[8] == "1" or nil
            elseif id == 0 then
                feed.saved_at, feed.tsm_from, feed.tsm_to = num(p[3]), num(p[4]), num(p[5])
            else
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
    end

    return feed
end

-- Parses and stores; true and a summary line, or false and the reason.
function ns.importText(s)
    local d = ns.db()
    local feed, err = ns.parseImport(s, d.interface)
    if not feed then
        return false, err
    end

    d.feed = feed
    ns._index = nil
    return true, string.format("Imported %d %s positions.", #feed.positions, GAME_LABEL[feed.game])
end

-- Since the import ------------------------------------------------------------------------------

local NET = 1 - ns.AH_CUT

local round = ns.whole

-- Fills the derived fields from held, cost and floor, as PositionsService does.
local function revalue(p, margin)
    if p.held > 0 then
        local avg = p.cost / p.held
        p.avg_cost = round(avg)
        p.break_even = math.ceil(avg / NET)
        p.target_sell = math.ceil(avg * (1 + margin / 100) / NET)
        if p.floor then
            p.unrealized = round(p.held * p.floor * NET) - round(p.cost)
            p.status = p.floor * NET > avg and "profit" or "underwater"
        end
    end
end

-- The feed's positions and summary with the addon's own buys, sales and lost deposits after
-- the feed (ns.after) replayed on top at weighted average cost (Support\Holding's rules). Changed
-- positions carry `delta` = { bought, sold, realized }. A merge state is replayed up to a row of
-- the decoded log and resumes from there (ns.positions); ns.merge does it all at once.
local function mergeState(feed)
    local m = { feed = feed, cut = ns.cutoff(feed), byId = {}, order = {}, n = 0, total = { bought = 0, sold = 0, realized = 0 } }
    local exact = feed.cost or {}
    for _, p in ipairs(feed.positions or {}) do
        local q = {}
        for k, v in pairs(p) do
            q[k] = v
        end
        -- The site's exact cost basis when sent (1.5.0+), else from the rounded average.
        q.cost = exact[p.item_id] or (p.avg_cost or 0) * p.held
        m.byId[p.item_id] = q
        m.order[#m.order + 1] = q
    end
    return m
end

local function touch(p)
    if not p.delta then
        p.delta = { bought = 0, sold = 0, realized = 0, before = p.unrealized or 0 }
    end
    return p.delta
end

local function newPosition(m, id)
    local p = { item_id = id, held = 0, cost = 0, stats_ready = false }
    m.byId[id] = p
    m.order[#m.order + 1] = p
    return p
end

-- Replays the decoded rows m.n+1 .. L.n into the state. A lost deposit counts where the site would
-- book it: an item it tracks (feed.tracked, 1.5.0+) or one with a position here.
local function replay(m, L)
    local cut, total, tracked = m.cut, m.total, m.feed.tracked or {}
    for i = m.n + 1, L.n do
        local kind, t, id, qty, a, b = L.kind[i], L.t[i], L.id[i], L.qty[i], L.a[i], L.b[i]
        if t and id and ns.after(cut, L, i) then
            local p = m.byId[id]
            if kind == "buy" and qty > 0 then
                if not p then
                    p = newPosition(m, id)
                end
                p.held = p.held + qty
                p.cost = p.cost + a
                touch(p).bought = p.delta.bought + qty
                total.bought = total.bought + qty
            elseif kind == "sale" and p and p.held > 0 and qty > 0 then
                local q = math.min(qty, p.held)
                local unit = p.cost / p.held
                local pnl = (a - b) * q / qty - unit * q
                p.held = p.held - q
                p.cost = p.cost - unit * q
                touch(p)
                p.delta.sold = p.delta.sold + q
                p.delta.realized = p.delta.realized + pnl
                total.sold = total.sold + q
                total.realized = total.realized + pnl
            elseif kind == "deposit" and (p or tracked[id]) then
                p = p or newPosition(m, id)
                touch(p).realized = p.delta.realized - a
                total.realized = total.realized - a
            end
        end
    end
    m.n = L.n
end

-- A state's open positions, summary and since-import totals (nil when nothing changed).
local function mergeResult(m)
    local feed, total = m.feed, m.total
    local unrealized = 0
    local out = {}
    for _, p in ipairs(m.order) do
        if p.delta then
            revalue(p, feed.margin or 0)
            if p.held == 0 then
                p.unrealized = nil
            end
            unrealized = unrealized + (p.unrealized or 0) - p.delta.before
        end
        if p.held > 0 then
            out[#out + 1] = p
        end
    end

    local s = feed.summary or {}
    local summary = {
        realized = round((s.realized or 0) + total.realized),
        unrealized = s.unrealized and round(s.unrealized + unrealized),
        stock_at_floor = s.stock_at_floor,
    }
    local delta = nil
    if total.bought > 0 or total.sold > 0 or total.realized ~= 0 then
        delta = { bought = total.bought, sold = total.sold, realized = total.realized, unrealized = unrealized }
    end
    return out, summary, delta
end

function ns.merge(feed, events)
    local m = mergeState(feed)
    replay(m, ns.decoded(events or {}))
    return mergeResult(m)
end

-- Merged positions, summary and the since-import totals (nil when nothing changed). Started over
-- for a new feed or a newly decoded log (L.gen); otherwise only new records are replayed.
local merged

function ns.positions()
    local feed = ns.feed()
    if not feed then
        return {}, {}, nil
    end

    local d = WowFlipLedgerDB
    local L = ns.decoded(type(d) == "table" and d.events or {})
    if not (merged and merged.feed == feed and merged.gen == L.gen) then
        merged = mergeState(feed)
        merged.gen = L.gen
    end
    if not merged.result or merged.n < L.n then
        replay(merged, L)
        merged.result = { mergeResult(merged) }
        ns._index = nil
    end
    return unpack(merged.result)
end

-- Positions by item id, rebuilt with ns.positions().
function ns.index()
    local positions = ns.positions()
    if ns._index then
        return ns._index
    end

    local idx = { pos = {} }
    for _, p in ipairs(positions) do
        idx.pos[p.item_id] = p
    end

    ns._index = idx
    return idx
end

function ns.age()
    local feed = ns.feed()
    if feed and feed.generated_at then
        return math.max(0, time() - feed.generated_at)
    end
end

-- Age of the data and whether it is past STALE_AFTER (nil, false when there is no feed time).
function ns.stale()
    local age = ns.age()
    return age, age ~= nil and age > ns.STALE_AFTER
end

function ns.ageText(seconds)
    if seconds < 90 then
        return "just now"
    elseif seconds < ns.HOUR then
        return math.floor(seconds / 60) .. " min ago"
    elseif seconds < ns.DAY then
        return math.floor(seconds / ns.HOUR) .. " h ago"
    end
    return math.floor(seconds / ns.DAY) .. " d ago"
end

-- One line saying how fresh the data is, and a color name for it.
function ns.freshness()
    local feed = ns.feed()
    if not feed then
        return "No data yet. Upload your file on the site, then /wfl import.", "red"
    end

    local age, stale = ns.stale()
    local text = "Data as of " .. (age and ns.ageText(age) or "an unknown time")
    local color = "gray"

    if stale then
        text = text .. " (old: upload again and /wfl import)"
        color = "amber"
    end
    if feed.prices_stale then
        text = text .. " - prices stale"
        color = "amber"
    end

    return text, color
end

-- "+5 bought, 3 sold, 1g realized": the addon's own records since the import, not yet on the site.
function ns.deltaText(t)
    local parts = {}
    if t.bought > 0 then
        parts[#parts + 1] = "+" .. t.bought .. " bought"
    end
    if t.sold > 0 then
        parts[#parts + 1] = t.sold .. " sold"
    end
    if t.realized ~= 0 then
        parts[#parts + 1] = ns.money(ns.whole(t.realized)) .. " realized"
    end
    return table.concat(parts, ", ")
end

-- Text and color name; nil when the market is neither.
local function marketText(p)
    if p.market == "below" then
        return "below typical", "green"
    elseif p.market == "above" then
        return "above typical", "amber"
    end
end

-- Profit green, loss red, zero white, unknown gray.
local function pnlColor(v)
    if v == nil then
        return "gray"
    elseif v == 0 then
        return "white"
    end
    return v > 0 and "green" or "red"
end

-- Vendor sell price of one item in copper; nil when unknown or 0.
function ns.vendorUnit(id)
    local info = (C_Item and C_Item.GetItemInfo) or GetItemInfo
    if not info then
        return nil
    end
    local unit = select(11, info(id))
    if type(unit) == "number" and unit > 0 then
        return unit
    end
end

-- The tooltip's own sell price is the whole stack's; this line adds the per-item price.
-- stackTotal is that price in copper, or nil when the tooltip has no Sell Price line (e.g. AH
-- listings): then it shows the unit price. nil when the price is unknown, or the game already
-- shows it for a single item.
function ns.vendorLine(id, stackTotal)
    local unit = ns.vendorUnit(id)
    if not unit then
        return nil
    end
    if stackTotal == nil then
        return { "Vendor sell", ns.money(unit), "gray" }
    end
    local count = ns.whole(stackTotal / unit)
    if count > 1 then
        return { "Vendor sell", ns.money(unit) .. " each (x" .. count .. ")", "gray" }
    end
end

-- History from the addon's own records ---------------------------------------------------------

local HISTORY_DAYS = 30

-- Per item: units and copper bought, sold (gross, as listed) all time and in the last 30 days, the
-- highest and lowest sale per unit, expiries (auctions, all time and since the newest sale) and
-- the newest sale. Only what this addon recorded. New records are added as they come (ns.decoded);
-- an item's 30-day figures are recounted from its own sales when the hour turns or it sells again.
-- With an imported feed, `after` holds the same expiry times and newest sale for records the feed
-- does not hold yet (ns.after).
local hist = { gen = nil, n = 0, items = {} }

-- One record per auction (mail attachment), whatever its stack size. Times are kept and counted
-- against the newest sale when read: mail is back-dated, so log order is not time order.
local function addExpired(e, t)
    e.expiredAt[#e.expiredAt + 1] = t
    if not e.lastExpiredAt or t > e.lastExpiredAt then
        e.lastExpiredAt = t
    end
end

local function addSold(e, t)
    if not e.lastSoldAt or t > e.lastSoldAt then
        e.lastSoldAt = t
    end
end

-- Expiries after soldAt (all of them when nil).
local function expiredSince(times, soldAt)
    if not soldAt then
        return #times
    end
    local n = 0
    for _, t in ipairs(times) do
        if t > soldAt then
            n = n + 1
        end
    end
    return n
end

function ns.history(id)
    local d = WowFlipLedgerDB
    local L = ns.decoded(type(d) == "table" and d.events or {})
    local feed = ns.feed()
    local cut = feed and feed.expiries and ns.cutoff(feed)
    if hist.gen ~= L.gen or hist.cut ~= (cut and cut.key) then
        hist.gen, hist.cut, hist.n, hist.items = L.gen, cut and cut.key, 0, {}
    end

    for i = hist.n + 1, L.n do
        local kind, t, item, qty, a = L.kind[i], L.t[i], L.id[i], L.qty[i], L.a[i]
        local trade = qty > 0 and (kind == "buy" or kind == "sale")
        if t and item and (trade or kind == "expired") then
            local s = hist.items[item]
            if not s then
                s = { bought = 0, boughtCopper = 0, sold = 0, soldCopper = 0, sold30 = 0, soldCopper30 = 0, sales = {}, expired = 0, expiredAt = {} }
                hist.items[item] = s
            end
            if kind == "buy" then
                s.bought = s.bought + qty
                s.boughtCopper = s.boughtCopper + a
            elseif kind == "sale" then
                local unit = a / qty
                s.sold = s.sold + qty
                s.soldCopper = s.soldCopper + a
                s.sales[#s.sales + 1] = i
                if not s.lastSoldAt or t >= s.lastSoldAt then
                    s.lastSoldAt, s.lastSoldUnit = t, unit
                end
                if not s.soldHigh or unit > s.soldHigh then
                    s.soldHigh, s.soldHighAt = unit, t
                end
                if not s.soldLow or unit < s.soldLow then
                    s.soldLow, s.soldLowAt = unit, t
                end
            else
                s.expired = s.expired + 1
                addExpired(s, t)
            end
            if cut and kind ~= "buy" and ns.after(cut, L, i) then
                local a = s.after
                if not a then
                    a = { expiredAt = {} }
                    s.after = a
                end
                if kind == "sale" then
                    addSold(a, t)
                else
                    addExpired(a, t)
                end
            end
        end
    end
    hist.n = L.n

    local s = hist.items[id]
    if not s then
        return nil
    end

    local now = time()
    local hour = math.floor(now / ns.HOUR)
    if s.windowHour ~= hour or s.windowSales ~= #s.sales then
        local cutoff = now - HISTORY_DAYS * ns.DAY
        s.sold30, s.soldCopper30 = 0, 0
        for _, i in ipairs(s.sales) do
            if L.t[i] >= cutoff then
                s.sold30 = s.sold30 + L.qty[i]
                s.soldCopper30 = s.soldCopper30 + L.a[i]
            end
        end
        s.windowHour, s.windowSales = hour, #s.sales
    end
    if s.sinceN ~= s.expired or s.sinceSold ~= s.lastSoldAt then
        s.expiredSince = expiredSince(s.expiredAt, s.lastSoldAt)
        s.sinceN, s.sinceSold = s.expired, s.lastSoldAt
    end
    return s
end

-- "120 @ 11g avg"
local function avgText(qty, copper)
    return qty .. " @ " .. ns.money(copper / qty) .. " avg"
end

-- An item's expiry counts (expired, expiredSince, lastExpiredAt, sold) or nil. When the import
-- names the item: the site's counts up to feed.through plus own records after it (an own sale
-- after it starts the count over); own records at or before it are the site's already. Otherwise
-- the addon's own records alone (the site had no expiry of it).
local function expiryCounts(id, s)
    local feed = ns.feed()
    local e = feed and feed.expiries and feed.expiries[id]
    if not e then
        return s and { expired = s.expired, expiredSince = s.expiredSince, lastExpiredAt = s.lastExpiredAt, sold = s.lastSoldAt ~= nil }
    end
    local x = { expired = e.total, expiredSince = e.since, lastExpiredAt = e.last_expired_at, sold = e.sold }
    local a = s and s.after
    if a then
        x.expired = x.expired + #a.expiredAt
        if a.lastSoldAt then
            x.expiredSince, x.sold = expiredSince(a.expiredAt, a.lastSoldAt), true
        else
            x.expiredSince = x.expiredSince + #a.expiredAt
        end
        if a.lastExpiredAt and a.lastExpiredAt > x.lastExpiredAt then
            x.lastExpiredAt = a.lastExpiredAt
        end
    end
    return x
end

local function expiryLines(x, now, add)
    if not x or x.expiredSince <= 0 then
        return
    end
    local since = x.sold and " since last sale" or ", never sold"
    local age = ns.ageText(math.max(0, now - x.lastExpiredAt))
    add("Expired", x.expiredSince .. "×" .. since .. " (last " .. age .. ")", x.expiredSince >= 3 and "amber" or "white")
    if x.expired ~= x.expiredSince then
        add("Expired all time", x.expired .. "×", "gray")
    end
end

-- AH seen, last sold, sold and bought averages, expiries; appended to lines through add.
local function historyLines(id, add)
    local now = time()
    for _, e in ipairs(ns.seenByHouse and ns.seenByHouse(id) or {}) do
        local label = ns.HOUSES[e.house]
        add(label and ("AH seen (" .. label .. ")") or "AH seen", ns.money(e.lowest) .. " (" .. ns.ageText(math.max(0, now - e.t)) .. ")")
    end

    local s = ns.history(id)
    local x = expiryCounts(id, s)
    if not s then
        expiryLines(x, now, add)
        return
    end
    if s.lastSoldAt then
        add("Last sold", ns.money(s.lastSoldUnit) .. " (" .. ns.ageText(math.max(0, now - s.lastSoldAt)) .. ")")
    end
    if s.sold > 0 then
        add("Sold", avgText(s.sold, s.soldCopper))
    end
    if #s.sales >= 2 and s.soldLow ~= s.soldHigh then
        add("Sold range", ns.money(s.soldLow) .. " – " .. ns.money(s.soldHigh))
    end
    if s.sold30 > 0 then
        add("Sold " .. HISTORY_DAYS .. "d", avgText(s.sold30, s.soldCopper30))
    end
    expiryLines(x, now, add)
    if s.bought > 0 then
        add("Bought", avgText(s.bought, s.boughtCopper))
    end
end

-- Lines for an item's tooltip: { left, right, colorName, group }; group is "position" or "history".
-- nil when there is nothing to show.
function ns.tooltipLines(id)
    local idx = ns.index()
    local p = idx.pos[id]

    local lines = {}
    local group = "position"
    local function add(left, right, color)
        lines[#lines + 1] = { left, right, color or "white", group }
    end

    if p then
        add("Held", p.held .. " (avg " .. ns.money(p.avg_cost) .. ")")
        add("Break-even", ns.money(p.break_even))
        if p.target_sell then
            add("Target sell", ns.money(p.target_sell))
        end
        if p.floor then
            add("Floor now", ns.money(p.floor))
        else
            add("Floor now", "no price yet", "gray")
        end
        if p.unrealized ~= nil then
            add("Unrealized", ns.money(p.unrealized), pnlColor(p.unrealized))
        end
        local market, marketColor = marketText(p)
        if market then
            add("Market", market, marketColor)
        elseif not p.stats_ready then
            add("Market", "collecting data", "gray")
        end
        if p.delta then
            add("Since import", ns.deltaText(p.delta), "gray")
        end

        local age, stale = ns.stale()
        if stale then
            add("Ledger data", ns.ageText(age), "amber")
        end
    end

    group = "history"
    historyLines(id, add)

    return #lines > 0 and lines or nil
end

-- Rows for the panel, one per position: { cells = {6 strings}, colors = { [column] = colorName } }.
function ns.rows()
    local out = {}
    for _, p in ipairs((ns.positions())) do
        local state, color = "no price", "gray"
        if p.status == "profit" then
            state, color = "profit", "green"
        elseif p.status == "underwater" then
            state, color = "underwater", "red"
        end
        -- The market part keeps its own tint (above typical is amber) when the state's differs.
        local market, marketColor = marketText(p)
        if market then
            if marketColor ~= color then
                market = ns.colorCode(marketColor) .. market .. "|r"
            end
            state = state .. ", " .. market
        end

        out[#out + 1] = {
            cells = { ns.esc(ns.itemName(p.item_id)), tostring(p.held), ns.money(p.avg_cost), ns.money(p.floor), ns.money(p.unrealized), state },
            colors = { [5] = pnlColor(p.unrealized), [6] = color },
        }
    end

    return out
end

function ns.print(msg)
    print("|cff66ccff[WFL]|r " .. msg)
end

-- Saved variables -----------------------------------------------------------------------------

ns.SCHEMA = 1

-- The table defaults were last applied to. WoW replaces the global when it loads the saved file,
-- so defaults are applied again whenever the table changes, and otherwise only once.
local ready

function ns.db()
    local d = WowFlipLedgerDB
    if d == ready and d ~= nil then
        return d
    end
    if type(d) ~= "table" then
        d = {}
        WowFlipLedgerDB = d
    end

    d.schema = ns.SCHEMA
    d.events = d.events or {}
    d.unresolved = d.unresolved or {}
    d.names = d.names or {}
    d.seen = d.seen or {}
    d.salt = d.salt or tostring(math.floor(time() * 7919 + (GetTime and GetTime() or 0) * 1000))
    d.missed = d.missed or 0
    d.lots = d.lots or {}
    d.charRealms = d.charRealms or {}
    d.pendingRealm = d.pendingRealm or {}
    d.depositMissed = d.depositMissed or 0
    d.ahSeen = d.ahSeen or {}
    d.saves = d.saves or {}
    ns.seqSync(d)
    -- Which client wrote the file (120105 retail, 16001 Forever, 11509 Classic Era): the server
    -- refuses a file uploaded as another game.
    d.interface = ns.interface() or d.interface

    ready = d
    if ns.repairRealms then
        ns.repairRealms(d)
    end
    return d
end

-- Events --------------------------------------------------------------------------------------

-- One frame for the whole addon; a second handler for an event runs after the first.
local frame = CreateFrame("Frame")
local handlers = {}

function ns.on(event, fn)
    local prior = handlers[event]
    handlers[event] = prior and function(...)
        prior(...)
        fn(...)
    end or fn
    -- An event this client does not have must not break the others.
    pcall(frame.RegisterEvent, frame, event)
end

frame:SetScript("OnEvent", function(self, event, ...)
    local fn = handlers[event]
    if fn then
        fn(self, ...)
    end
end)

-- Registered before every other file's handlers, so they all see the new house.
ns.on("AUCTION_HOUSE_SHOW", function()
    house = readHouse()
    visited = house
end)
ns.on("AUCTION_HOUSE_CLOSED", function()
    house = ""
end)
