-- The /wfl window: positions.
local ADDON, ns = ...

local ROW_H = 18
local COLS = {
    { x = 4, w = 200 },
    { x = 208, w = 50 },
    { x = 262, w = 100 },
    { x = 366, w = 100 },
    { x = 470, w = 100 },
    { x = 574, w = 130 },
}
local HEADERS = { "Item", "Held", "Avg cost", "Floor", "Unrealized", "Status" }
local STRIPE_ALPHA = 0.04
local HOVER_ALPHA = 0.1

local frame, body, content, summary, empty
local pool = {}

local setColor = ns.setColor

local function row(i)
    if pool[i] then
        return pool[i]
    end

    local r = CreateFrame("Frame", nil, content)
    r:SetSize(710, ROW_H)
    r:SetPoint("TOPLEFT", 0, -(i - 1) * ROW_H)
    r.cells = {}

    -- Faint stripe on odd rows; a brighter band under the mouse. The pool keeps each row's index,
    -- so stripes stay put as the list changes.
    r.stripe = r:CreateTexture(nil, "BACKGROUND")
    r.stripe:SetAllPoints(r)
    r.stripe:SetColorTexture(1, 1, 1, i % 2 == 1 and STRIPE_ALPHA or 0)
    r.hover = r:CreateTexture(nil, "BORDER")
    r.hover:SetAllPoints(r)
    r.hover:SetColorTexture(1, 1, 1, HOVER_ALPHA)
    r.hover:Hide()
    r:EnableMouse(true)
    r:SetScript("OnEnter", function(self) self.hover:Show() end)
    r:SetScript("OnLeave", function(self) self.hover:Hide() end)

    for c, col in ipairs(COLS) do
        local fs = r:CreateFontString(nil, "ARTWORK", "GameFontHighlightSmall")
        fs:SetPoint("LEFT", r, "LEFT", col.x, 0)
        fs:SetWidth(col.w)
        fs:SetJustifyH("LEFT")
        fs:SetWordWrap(false)
        r.cells[c] = fs
    end

    pool[i] = r
    return r
end

local function refresh()
    local text, color = ns.freshness()
    local feed = ns.feed()

    if feed then
        local _, s, delta = ns.positions()
        text = text .. "   Realized " .. ns.money(s.realized) .. "   Unrealized " .. ns.money(s.unrealized)
        if delta then
            text = text .. "\nSince import: " .. ns.deltaText(delta) .. " (not on the site yet)"
        end
    end
    summary:SetText(text)
    setColor(summary, color)

    local rows = ns.rows()

    -- Say why the table is empty instead of leaving a blank window.
    if not feed then
        empty:SetText("No ledger data yet.\n\nUpload your file on the site, open Send to addon,\nthen type /wfl import and paste it.")
    elseif #rows == 0 then
        empty:SetText("No open positions in your ledger.")
    else
        empty:SetText("")
    end

    for i, data in ipairs(rows) do
        local r = row(i)
        r:Show()
        for c = 1, #COLS do
            r.cells[c]:SetText(data.cells[c] or "")
            setColor(r.cells[c], data.colors[c])
        end
    end
    for i = #rows + 1, #pool do
        pool[i]:Hide()
    end

    content:SetHeight(math.max(1, #rows * ROW_H))
end

local function build()
    -- MEDIUM, as before: the Support and import dialogs open above it.
    frame, body = ns.newDialog("WowFlipLedgerFrame", 760, 470, "WoW Flip Ledger", { drag = true, strata = "MEDIUM" })

    summary = body:CreateFontString(nil, "OVERLAY", "GameFontHighlightSmall")
    summary:SetPoint("TOPLEFT", 12, -32)
    summary:SetWidth(600)
    summary:SetJustifyH("LEFT")

    local support = CreateFrame("Button", nil, body, "UIPanelButtonTemplate")
    support:SetSize(92, 22)
    support:SetPoint("TOPRIGHT", -28, -28)
    support:SetText("Support")
    support:SetScript("OnClick", function() ns.showSupport() end)

    empty = body:CreateFontString(nil, "OVERLAY", "GameFontNormal")
    empty:SetPoint("CENTER", body, "CENTER", 0, -20)
    empty:SetWidth(560)
    empty:SetJustifyH("CENTER")

    -- Header bar: gold labels on a darker band, a thin gold rule under it.
    local band = body:CreateTexture(nil, "BACKGROUND")
    band:SetPoint("TOPLEFT", 12, -54)
    band:SetPoint("TOPRIGHT", -32, -54)
    band:SetHeight(20)
    band:SetColorTexture(0, 0, 0, 0.35)
    local rule = body:CreateTexture(nil, "ARTWORK")
    rule:SetPoint("TOPLEFT", band, "BOTTOMLEFT")
    rule:SetPoint("TOPRIGHT", band, "BOTTOMRIGHT")
    rule:SetHeight(1)
    local gold = ns.color("gold")
    rule:SetColorTexture(gold[1], gold[2], gold[3], 0.4)

    for c, col in ipairs(COLS) do
        local fs = body:CreateFontString(nil, "OVERLAY", "GameFontNormalSmall")
        fs:SetPoint("TOPLEFT", 16 + col.x, -58)
        fs:SetWidth(col.w)
        fs:SetJustifyH("LEFT")
        fs:SetText(HEADERS[c])
        setColor(fs, "gold")
    end

    local scroll = CreateFrame("ScrollFrame", nil, body, "UIPanelScrollFrameTemplate")
    scroll:SetPoint("TOPLEFT", 12, -76)
    scroll:SetPoint("BOTTOMRIGHT", -32, 14)

    content = CreateFrame("Frame", nil, scroll)
    content:SetSize(710, 1)
    scroll:SetScrollChild(content)

    frame:SetScript("OnShow", refresh)
end

function ns.refreshPanel()
    if frame and frame:IsShown() then
        refresh()
    end
end

function ns.togglePanel()
    if not frame then
        build()
    end
    if frame:IsShown() then
        frame:Hide()
    else
        frame:Show()
    end
end
