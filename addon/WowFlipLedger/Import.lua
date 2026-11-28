-- The /wfl import window: paste the text from the site's "Send to addon" page.
local ADDON, ns = ...

local frame, box, status

local function setStatus(text, color)
    status:SetText(text)
    ns.setColor(status, color)
end

local function import()
    local ok, msg = ns.importText(box:GetText())
    setStatus(msg, ok and "green" or "red")
    if ok then
        ns.print(msg)
        box:SetText("")
        if ns.refreshPanel then
            ns.refreshPanel()
        end
    end
end

local function build()
    frame = ns.newFrame("WowFlipLedgerImport")
    frame:SetSize(520, 300)
    frame:SetPoint("CENTER")
    frame:SetFrameStrata("DIALOG")
    frame:SetMovable(true)
    frame:EnableMouse(true)
    frame:RegisterForDrag("LeftButton")
    frame:SetScript("OnDragStart", frame.StartMoving)
    frame:SetScript("OnDragStop", frame.StopMovingOrSizing)
    frame:Hide()
    tinsert(UISpecialFrames, "WowFlipLedgerImport")

    -- Drawn on a child above the template's inset, as in Panel.lua.
    local body = CreateFrame("Frame", nil, frame)
    body:SetAllPoints(frame)
    body:SetFrameLevel(frame:GetFrameLevel() + 5)

    local title = body:CreateFontString(nil, "OVERLAY", "GameFontNormal")
    title:SetPoint("TOPLEFT", 12, -6)
    title:SetText("WoW Flip Ledger: import")

    local help = body:CreateFontString(nil, "OVERLAY", "GameFontHighlightSmall")
    help:SetPoint("TOPLEFT", 12, -32)
    help:SetWidth(490)
    help:SetJustifyH("LEFT")
    help:SetText("On the site, open Send to addon and press Copy. Paste here with Ctrl+V, then Import.")

    local scroll = CreateFrame("ScrollFrame", nil, body, "UIPanelScrollFrameTemplate")
    scroll:SetPoint("TOPLEFT", 14, -56)
    scroll:SetPoint("BOTTOMRIGHT", -34, 64)

    box = CreateFrame("EditBox", nil, scroll)
    box:SetMultiLine(true)
    box:SetMaxLetters(0)
    box:SetAutoFocus(false)
    box:SetFontObject(ChatFontNormal)
    box:SetWidth(460)
    box:SetScript("OnEscapePressed", function() frame:Hide() end)
    scroll:SetScrollChild(box)

    local button = CreateFrame("Button", nil, body, "UIPanelButtonTemplate")
    button:SetSize(100, 22)
    button:SetPoint("BOTTOMRIGHT", -14, 30)
    button:SetText("Import")
    button:SetScript("OnClick", import)

    status = body:CreateFontString(nil, "OVERLAY", "GameFontHighlightSmall")
    status:SetPoint("BOTTOMLEFT", 14, 34)
    status:SetWidth(370)
    status:SetJustifyH("LEFT")

    frame:SetScript("OnShow", function()
        setStatus(ns.freshness())
        box:SetFocus()
    end)
end

function ns.showImport()
    if not frame then
        build()
    end
    frame:Show()
end
