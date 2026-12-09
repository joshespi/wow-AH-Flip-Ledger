local _, ns = ...

-- Where to find or tip the author: { label, value }, in display order.
ns.SUPPORT_LINKS = {
    { "Discord", "https://discord.gg/6QXzmaSjW" },
    { "Venmo", "https://venmo.com/u/Josh-Espinoza-18" },
    { "GitHub Sponsors", "https://github.com/sponsors/joshespi" },
    { "Bitcoin address", "bc1q3742790fs0xe93nlcj3e4ta5m0fenykkt5euqq" },
}

local frame

local function build()
    local body
    frame, body = ns.newDialog("WowFlipLedgerSupport", 505, 207, "WoW Flip Ledger Support")

    local help = body:CreateFontString(nil, "OVERLAY", "GameFontHighlightSmall")
    help:SetPoint("TOPLEFT", 14, -34)
    help:SetText("Select a field and press Ctrl+C to copy.")

    for i, link in ipairs(ns.SUPPORT_LINKS) do
        local y = -64 - (i - 1) * 35
        local value = link[2]
        local label = body:CreateFontString(nil, "OVERLAY", "GameFontNormalSmall")
        label:SetPoint("TOPLEFT", 14, y - 6)
        label:SetText(link[1])

        local box = CreateFrame("EditBox", nil, body, "InputBoxTemplate")
        box:SetSize(355, 22)
        box:SetPoint("TOPLEFT", 130, y)
        box:SetAutoFocus(false)
        box:SetText(value)
        box:SetCursorPosition(0)
        box:SetScript("OnEditFocusGained", function(self) self:HighlightText() end)
        box:SetScript("OnTextChanged", function(self, userInput)
            if userInput then
                self:SetText(value)
                self:HighlightText()
            end
        end)
        box:SetScript("OnEnterPressed", function(self) self:ClearFocus() end)
        box:SetScript("OnEscapePressed", function() frame:Hide() end)
    end
end

function ns.showSupport()
    if not frame then
        build()
    end
    frame:Show()
end
