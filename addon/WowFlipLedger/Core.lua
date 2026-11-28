-- Shared helpers. The ledger comes from the site as text pasted into /wfl import (stored in
-- WowFlipLedgerDB.feed).
-- Records the addon made after the import are replayed on top (ns.positions).
local ADDON, ns = ...

ns.STALE_AFTER = 24 * 3600

-- Rounds to a whole number; non-numbers are 0.
function ns.whole(n)
    return math.floor((tonumber(n) or 0) + 0.5)
end

ns.COLOR = {
    green = { 0.3, 1, 0.3 },
    red = { 1, 0.3, 0.3 },
    amber = { 1, 0.8, 0.2 },
    gray = { 0.6, 0.6, 0.6 },
    blue = { 0.4, 0.8, 1 },
    white = { 1, 1, 1 },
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

-- The client's name for an item; imported positions carry ids only.
function ns.itemName(id)
    local name = (C_Item and C_Item.GetItemNameByID and C_Item.GetItemNameByID(id)) or (GetItemInfo and GetItemInfo(id))
    return name or ("Item #" .. tostring(id))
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

local function num(s)
    if s == nil or s == "" then
        return nil
    end
    return tonumber(s)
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

    local f = split(body, ":")
    if f[1] ~= "WFL1" or #f ~= 12 then
        return nil, "This text is from a newer version of the site. Update the addon."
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

local NET = 0.95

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
-- feed.through replayed on top at weighted average cost (Support\Holding's rules). Changed
-- positions carry `delta` = { bought, sold, realized }.
function ns.merge(feed, events)
    local through = feed.through or 0
    local byId, order = {}, {}
    for _, p in ipairs(feed.positions or {}) do
        local q = {}
        for k, v in pairs(p) do
            q[k] = v
        end
        q.cost = (p.avg_cost or 0) * p.held
        byId[p.item_id] = q
        order[#order + 1] = q
    end

    local total = { bought = 0, sold = 0, realized = 0, unrealized = 0 }
    local function touch(p)
        if not p.delta then
            p.delta = { bought = 0, sold = 0, realized = 0, before = p.unrealized or 0 }
        end
        return p.delta
    end

    for _, row in ipairs(events or {}) do
        local e = split(row, "|")
        local kind, t, id, qty, a, b = e[1], num(e[2]), num(e[4]), num(e[5]) or 0, num(e[6]) or 0, num(e[7]) or 0
        if t and id and t > through then
            local p = byId[id]
            if kind == "buy" and qty > 0 then
                if not p then
                    p = { item_id = id, held = 0, cost = 0, stats_ready = false }
                    byId[id] = p
                    order[#order + 1] = p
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
            elseif kind == "deposit" and p then
                touch(p).realized = p.delta.realized - a
                total.realized = total.realized - a
            end
        end
    end

    local out = {}
    for _, p in ipairs(order) do
        if p.delta then
            revalue(p, feed.margin or 0)
            if p.held == 0 then
                p.unrealized = nil
            end
            total.unrealized = total.unrealized + (p.unrealized or 0) - p.delta.before
        end
        if p.held > 0 then
            out[#out + 1] = p
        end
    end

    local s = feed.summary or {}
    local summary = {
        realized = round((s.realized or 0) + total.realized),
        unrealized = s.unrealized and round(s.unrealized + total.unrealized),
        stock_at_floor = s.stock_at_floor,
    }
    local delta = (total.bought > 0 or total.sold > 0 or total.realized ~= 0) and total or nil
    return out, summary, delta
end

-- Merged positions, summary and the since-import totals (nil when nothing changed). Rebuilt when
-- the feed or the record log changes.
function ns.positions()
    local feed = ns.feed()
    if not feed then
        return {}, {}, nil
    end

    local d = WowFlipLedgerDB
    local events = type(d) == "table" and d.events or {}
    local key = tostring(feed) .. ":" .. #events .. ":" .. tostring(type(d) == "table" and d.last)
    local m = ns._merged
    if not (m and m.key == key and ns._index) then
        local positions, summary, delta = ns.merge(feed, events)
        m = { key = key, positions = positions, summary = summary, delta = delta }
        ns._merged = m
        ns._index = nil
    end
    return m.positions, m.summary, m.delta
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
    elseif seconds < 3600 then
        return math.floor(seconds / 60) .. " min ago"
    elseif seconds < 86400 then
        return math.floor(seconds / 3600) .. " h ago"
    end
    return math.floor(seconds / 86400) .. " d ago"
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

local function pnlColor(v)
    if v == nil then
        return "gray"
    end
    return v >= 0 and "green" or "red"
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
-- nil unless the stack holds more than one item.
function ns.vendorLine(id, stackTotal)
    local unit = ns.vendorUnit(id)
    if not unit or type(stackTotal) ~= "number" then
        return nil
    end
    local count = ns.whole(stackTotal / unit)
    if count > 1 then
        return { "Vendor sell", ns.money(unit) .. " each (x" .. count .. ")", "gray" }
    end
end

-- History from the addon's own records ---------------------------------------------------------

local HISTORY_DAYS = 30

-- Per item: units and copper bought, sold (gross, as listed) all time and in the last 30 days, and
-- the newest sale. Only what this addon recorded. Rebuilt when the log changes or the hour turns.
function ns.history(id)
    local d = WowFlipLedgerDB
    local events = type(d) == "table" and d.events or {}
    local now = time()
    local key = #events .. ":" .. tostring(type(d) == "table" and d.last) .. ":" .. math.floor(now / 3600)
    local h = ns._history
    if not (h and h.key == key and h.events == events) then
        h = { key = key, events = events, items = {} }
        local cutoff = now - HISTORY_DAYS * 86400
        for _, row in ipairs(events) do
            local e = split(row, "|")
            local kind, t, item, qty, a = e[1], num(e[2]), num(e[4]), num(e[5]) or 0, num(e[6]) or 0
            if t and item and qty > 0 and (kind == "buy" or kind == "sale") then
                local s = h.items[item]
                if not s then
                    s = { bought = 0, boughtCopper = 0, sold = 0, soldCopper = 0, sold30 = 0, soldCopper30 = 0 }
                    h.items[item] = s
                end
                if kind == "buy" then
                    s.bought = s.bought + qty
                    s.boughtCopper = s.boughtCopper + a
                else
                    s.sold = s.sold + qty
                    s.soldCopper = s.soldCopper + a
                    if t >= cutoff then
                        s.sold30 = s.sold30 + qty
                        s.soldCopper30 = s.soldCopper30 + a
                    end
                    if not s.lastSoldAt or t >= s.lastSoldAt then
                        s.lastSoldAt, s.lastSoldUnit = t, a / qty
                    end
                end
            end
        end
        ns._history = h
    end
    return h.items[id]
end

-- "120 @ 11g avg"
local function avgText(qty, copper)
    return qty .. " @ " .. ns.money(copper / qty) .. " avg"
end

-- AH seen, last sold, sold and bought averages; appended to lines through add.
local function historyLines(id, add)
    local now = time()
    local seenAt, seen
    if ns.lastSeen then
        seenAt, seen = ns.lastSeen(id)
    end
    if seen then
        add("AH seen", ns.money(seen) .. " (" .. ns.ageText(math.max(0, now - seenAt)) .. ")")
    end

    local s = ns.history(id)
    if not s then
        return
    end
    if s.lastSoldAt then
        add("Last sold", ns.money(s.lastSoldUnit) .. " (" .. ns.ageText(math.max(0, now - s.lastSoldAt)) .. ")")
    end
    if s.sold > 0 then
        add("Sold", avgText(s.sold, s.soldCopper))
    end
    if s.sold30 > 0 then
        add("Sold " .. HISTORY_DAYS .. "d", avgText(s.sold30, s.soldCopper30))
    end
    if s.bought > 0 then
        add("Bought", avgText(s.bought, s.boughtCopper))
    end
end

-- Lines for an item's tooltip: { left, right, colorName }. nil when there is nothing to show.
function ns.tooltipLines(id)
    local idx = ns.index()
    local p = idx.pos[id]

    local lines = {}
    local function add(left, right, color)
        lines[#lines + 1] = { left, right, color or "white" }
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
        local market = marketText(p)
        if market then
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
    -- Which client wrote the file (120105 retail, 16001 Forever, 11509 Classic Era): the server
    -- refuses a file uploaded as another game.
    local _, _, _, toc = (GetBuildInfo or function() end)()
    d.interface = tonumber(toc) or d.interface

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
