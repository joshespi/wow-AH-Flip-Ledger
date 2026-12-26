-- The minimap button: click opens the positions window, drag moves it around the edge. Also the
-- entry in Retail's addon menu (AddonCompartmentFunc in the TOC). Loaded last, so an error here
-- cannot stop another file's login handler.
local ADDON, ns = ...

-- Every client has this icon; the TOC's IconTexture names the same one.
local ICON = "Interface\\Icons\\INV_Misc_Coin_01"
-- Degrees counterclockwise from the right: the lower left, clear of the stock buttons.
local DEFAULT_ANGLE = 210
-- How far outside the minimap's edge the button's center sits.
local OUTSET = 5

local button

local function place()
    local angle = math.rad(tonumber(ns.db().minimapAngle) or DEFAULT_ANGLE)
    local radius = Minimap:GetWidth() / 2 + OUTSET
    button:ClearAllPoints()
    button:SetPoint("CENTER", Minimap, "CENTER", radius * math.cos(angle), radius * math.sin(angle))
end

-- While dragging: the angle from the minimap's center to the cursor.
local function follow()
    local mx, my = Minimap:GetCenter()
    if not mx then
        return
    end

    local scale = Minimap:GetEffectiveScale()
    local x, y = GetCursorPosition()
    ns.db().minimapAngle = ns.whole(math.deg(math.atan2(y / scale - my, x / scale - mx))) % 360
    place()
end

local function showTooltip(self)
    local text, color = ns.freshness()
    local c, hint = ns.color(color), ns.color("label")
    GameTooltip:SetOwner(self, "ANCHOR_LEFT")
    GameTooltip:SetText("WoW Flip Ledger")
    GameTooltip:AddLine(text, c[1], c[2], c[3])
    GameTooltip:AddLine("Click: positions. Drag: move.", hint[1], hint[2], hint[3])
    GameTooltip:Show()
end

local function build()
    button = CreateFrame("Button", "WowFlipLedgerMinimapButton", Minimap)
    button:SetSize(31, 31)
    button:SetFrameStrata("MEDIUM")
    button:SetFrameLevel(8)
    button:RegisterForClicks("LeftButtonUp")
    button:RegisterForDrag("LeftButton")
    button:SetHighlightTexture("Interface\\Minimap\\UI-Minimap-ZoomButton-Highlight")

    local icon = button:CreateTexture(nil, "BACKGROUND")
    icon:SetTexture(ICON)
    icon:SetSize(18, 18)
    icon:SetPoint("TOPLEFT", 7, -6)
    -- Crops the icon's square frame.
    icon:SetTexCoord(0.08, 0.92, 0.08, 0.92)

    local ring = button:CreateTexture(nil, "OVERLAY")
    ring:SetTexture("Interface\\Minimap\\MiniMap-TrackingBorder")
    ring:SetSize(53, 53)
    ring:SetPoint("TOPLEFT")

    button:SetScript("OnClick", function() ns.togglePanel() end)
    button:SetScript("OnEnter", showTooltip)
    button:SetScript("OnLeave", function() GameTooltip:Hide() end)
    button:SetScript("OnDragStart", function(self)
        GameTooltip:Hide()
        self:SetScript("OnUpdate", follow)
    end)
    button:SetScript("OnDragStop", function(self) self:SetScript("OnUpdate", nil) end)
    -- Hidden mid-drag, OnDragStop may never come.
    button:SetScript("OnHide", function(self) self:SetScript("OnUpdate", nil) end)
end

-- Shows or hides the button as saved; does nothing on a client without a minimap.
local function apply()
    if not Minimap then
        return
    end
    if ns.db().minimapHidden then
        if button then
            button:Hide()
        end
        return
    end
    if not button then
        build()
    end
    place()
    button:Show()
end

-- /wfl minimap
function ns.toggleMinimap()
    local d = ns.db()
    d.minimapHidden = not d.minimapHidden or nil
    apply()
    ns.print(d.minimapHidden and "Minimap button hidden. /wfl minimap shows it again." or "Minimap button shown.")
end

-- Retail's addon menu calls this global by name.
function WowFlipLedger_OnAddonCompartmentClick()
    ns.togglePanel()
end

ns.on("PLAYER_LOGIN", apply)
