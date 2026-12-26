-- What you hold, summed over your characters, written to WowFlipLedgerDB.inv as "item:qty" strings
-- when you log out or /reload. Per character: bags (rescanned as they change), bank (only while the bank
-- is open, since closed-bank slots read as empty), auctions and mail (as last seen). The warband
-- bank is shared, so it is kept once. Characters are keyed by a salted hash, never by name.
-- Gold is summed the same way into WowFlipLedgerDB.gold, one total per day.
local ADDON, ns = ...

local function hash(s)
    local h = 5381
    for i = 1, #s do
        h = (h * 33 + s:byte(i)) % 4294967296
    end
    return string.format("%08x", h)
end

local function computeKey()
    local guid = (UnitGUID and UnitGUID("player")) or "unknown"
    return hash(guid .. ns.db().salt)
end

-- Set at login, when the GUID is known; until then it is worked out on each call.
local key

local function charKey()
    return key or computeKey()
end

ns.charKey = charKey

local function add(map, id, qty)
    map[id] = (map[id] or 0) + (qty or 1)
end

local function merge(into, from)
    for id, qty in pairs(from or {}) do
        add(into, id, qty)
    end
end

-- Which store a container index belongs to, from the name Blizzard gives it (indices change
-- between patches; the names keep their meaning). nil skips it.
local function kindOf(name)
    local n = tostring(name):lower()

    if n:find("keyring") then
        return nil
    elseif n:find("account") then
        return "warband"
    elseif n:find("bank") then
        return "bank"
    end
    return "bags"
end

-- Container index -> store, worked out once. Keyed by index so an alias name cannot count a bag twice.
local stores = {}
if Enum and Enum.BagIndex then
    for name, index in pairs(Enum.BagIndex) do
        stores[index] = stores[index] or kindOf(name)
    end
end

local bankOpen = false

-- Between leaving the world and entering it again (zoning, logging out) the client answers gold and
-- bags as 0 and empty, so nothing is read then: the last values seen in play are what gets saved.
local leaving = false

local function scan(kinds)
    local out = {}

    if not (Enum and Enum.BagIndex and C_Container) then
        return out
    end

    for index, kind in pairs(stores) do
        local slots = kinds[kind] and C_Container.GetContainerNumSlots(index)

        if slots and slots > 0 then
            out[kind] = out[kind] or {}
            for slot = 1, slots do
                local info = C_Container.GetContainerItemInfo(index, slot)
                if info and info.itemID then
                    add(out[kind], info.itemID, info.stackCount)
                    ns.learn(info.itemID)
                end
            end
        end
    end

    return out
end

-- A character not seen for this long (deleted, transferred) no longer counts toward stock or gold.
ns.CHAR_DAYS = 90

-- This character's entry, stamped as seen now (c.t).
local function mine()
    local d = ns.db()
    d.chars = d.chars or {}

    local key = charKey()
    local c = d.chars[key] or {}
    d.chars[key] = c
    c.t = time()

    return c, d
end

-- Drops characters not seen for CHAR_DAYS. One with no stamp (older files) starts its clock now.
local function pruneChars(d)
    local now = time()
    for k, c in pairs(d.chars or {}) do
        if type(c) ~= "table" then
            d.chars[k] = nil
        elseif not tonumber(c.t) then
            c.t = now
        elseif now - c.t > ns.CHAR_DAYS * ns.DAY then
            d.chars[k] = nil
        end
    end
end

local function scanBags()
    if leaving then
        return
    end

    local c = mine()
    -- nil: no bag answered, not even the backpack. Keep what was seen before.
    c.bags = scan({ bags = true }).bags or c.bags
end

local function scanBank()
    if not bankOpen or leaving then
        return
    end

    local c, d = mine()
    local found = scan({ bank = true, warband = true })

    if found.bank then
        c.bank = found.bank
    end
    if found.warband then
        d.warband = found.warband
    end
end

local function scanAuctions()
    local ah = C_AuctionHouse
    if not (ah and ah.GetOwnedAuctions) then
        return
    end

    local c = mine()
    local auc = {}

    for _, a in ipairs(ah.GetOwnedAuctions() or {}) do
        local id = a.itemKey and a.itemKey.itemID
        -- Sold lots are money waiting in the mail, not stock.
        if id and (a.status == nil or a.status == 0) then
            add(auc, id, a.quantity)
            ns.learn(id)
        end
    end
    c.auc = auc
end

local function scanMail()
    if not (GetInboxNumItems and GetInboxItem) then
        return
    end

    local c = mine()
    local mail = {}

    for i = 1, (GetInboxNumItems()) do
        -- The header says whether there is anything to walk 16 slots for.
        if not GetInboxHeaderInfo or select(8, GetInboxHeaderInfo(i)) then
            for _, a in ipairs(ns.attachments(i)) do
                add(mail, a.id, a.qty)
            end
        end
    end
    c.mail = mail
end

-- Runs fn once, a moment after the first of a burst of calls (taking mail or moving bank items
-- fires the update event many times).
local function coalesced(delay, fn)
    local pending = false
    return function()
        if pending then
            return
        end
        pending = true
        C_Timer.After(delay, function()
            pending = false
            fn()
        end)
    end
end

local queueBags = coalesced(0.5, scanBags)
local queueBank = coalesced(1, scanBank)
local queueMail = coalesced(0.5, scanMail)

-- Gold: each character's last known gold (c.money) and the warband bank's (d.warbandMoney, Retail),
-- summed into d.gold as one "time|copper" string per UTC day (the day's last save wins).
ns.MAX_GOLD_DAYS = 400
local DAY = ns.DAY

local function noteMoney()
    if GetMoney and not leaving then
        mine().money = GetMoney()
    end
end

-- atLogin: a 0 may only mean the client has not loaded it yet, so it is not kept.
local function noteWarbandMoney(atLogin)
    if leaving then
        return
    end

    local account = Enum and Enum.BankType and Enum.BankType.Account
    if account and C_Bank and C_Bank.FetchDepositedMoney then
        local m = C_Bank.FetchDepositedMoney(account)
        if m and not (atLogin and m == 0) then
            ns.db().warbandMoney = m
        end
    end
end

local function flushGold(d)
    local total = d.warbandMoney
    for _, c in pairs(d.chars or {}) do
        if c.money then
            total = (total or 0) + c.money
        end
    end
    -- 0 is no reading yet (or one saved by 1.8.0 and older, which read gold at logout).
    if (total or 0) == 0 then
        return
    end

    d.gold = d.gold or {}
    local now = time()
    local lastT = d.gold[#d.gold] and ns.rowTime(d.gold[#d.gold])
    if lastT and math.floor(lastT / DAY) == math.floor(now / DAY) then
        d.gold[#d.gold] = nil
    end
    d.gold[#d.gold + 1] = string.format("%d|%.0f", now, total)
    while #d.gold > ns.MAX_GOLD_DAYS do
        table.remove(d.gold, 1)
    end
end

-- Sums every character's stores and the warband bank into d.inv.
function ns.flushInventory()
    local d = ns.db()
    local total = {}

    for _, c in pairs(d.chars or {}) do
        -- A store that was never scanned is nil.
        for _, name in ipairs({ "bags", "bank", "auc", "mail" }) do
            merge(total, c[name])
        end
    end
    merge(total, d.warband)

    local ids = {}
    for id in pairs(total) do
        ids[#ids + 1] = id
    end
    table.sort(ids)

    d.inv = {}
    for _, id in ipairs(ids) do
        d.inv[#d.inv + 1] = string.format("%d:%.0f", id, total[id])
    end
    d.last = time()
end

ns.on("PLAYER_LOGIN", function()
    key = computeKey()
end)
ns.on("PLAYER_LOGIN", scanBags)
ns.on("PLAYER_LOGIN", noteMoney)
ns.on("PLAYER_MONEY", noteMoney)
ns.on("ACCOUNT_MONEY", function() noteWarbandMoney() end)

ns.on("PLAYER_LEAVING_WORLD", function()
    leaving = true
end)
ns.on("PLAYER_ENTERING_WORLD", function()
    leaving = false
    noteMoney()
    noteWarbandMoney(true)
    queueBags()
end)

ns.on("BAG_UPDATE_DELAYED", function()
    queueBags()
    if bankOpen then
        queueBank()
    end
end)

ns.on("BANKFRAME_OPENED", function()
    bankOpen = true
    queueBank()
    noteWarbandMoney()
end)

ns.on("BANKFRAME_CLOSED", function()
    bankOpen = false
end)

ns.on("OWNED_AUCTIONS_UPDATED", scanAuctions)
ns.on("MAIL_INBOX_UPDATE", queueMail)

ns.on("PLAYER_LOGOUT", function()
    -- Gold and bags are not read here: see `leaving`.
    mine()
    -- Names learned this session may release sales that were waiting.
    ns.resolveWaiting()
    pruneChars(ns.db())
    ns.flushInventory()
    flushGold(ns.db())
    -- Last: every record added at logout must be inside this save.
    ns.stampSave()
end)
