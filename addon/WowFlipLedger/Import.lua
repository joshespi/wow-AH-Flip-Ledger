-- The ways the site's ledger text gets in: the Windows app's file at login, or pasted into the
-- /wfl import window (from the site's "Send to addon" page).
local ADDON, ns = ...

-- The app writes the text to its own addon, WowFlipLedger_Sync, while the game is closed. It loads
-- before this one (OptionalDeps) and sets WowFlipLedger_SyncData. Kept only when it is newer than
-- what is here: the player may have pasted since. Registered before Alerts.lua, so the login notice
-- sees it.
function ns.importSync()
    local text = WowFlipLedger_SyncData
    WowFlipLedger_SyncData = nil
    if type(text) ~= "string" then
        return
    end
    local feed = ns.parseImport(text, ns.db().interface)
    local have = ns.feed()
    -- parseImport refuses text for another game or a damaged one.
    if feed and feed.generated_at and not (have and (have.generated_at or 0) >= feed.generated_at) then
        ns.importText(text)
    end
end

ns.on("PLAYER_LOGIN", ns.importSync)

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
    local body
    frame, body = ns.newDialog("WowFlipLedgerImport", 520, 300, "WoW Flip Ledger: import", { drag = true })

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
