-- Drives Minimap.lua (the minimap button) under Lua 5.1 with stubbed WoW APIs. Run with
-- addon/tests/run.sh.
local ADDON_DIR = assert(arg[1], "usage: lua minimap.lua <addon dir>")

local T = dofile((arg[0]:match("^(.*)[/\]") or ".") .. "/harness.lua")
local check, eq = T.check, T.eq

T.stubClock()
strlower = string.lower
strtrim = function(s) return (s:gsub("^%s+", ""):gsub("%s+$", "")) end
SlashCmdList = {}

local printed = {}
function print(...) printed[#printed + 1] = table.concat({ ... }, " ") end

local tip = {}
GameTooltip = {
    SetOwner = function() tip = { lines = {} } end,
    SetText = function(_, s) tip.title = s end,
    AddLine = function(_, s) tip.lines[#tip.lines + 1] = s end,
    Show = function() tip.shown = true end,
    Hide = function() tip.shown = false end,
}

local function minimap()
    return {
        GetWidth = function() return 140 end,
        GetCenter = function() return 500, 400 end,
        GetEffectiveScale = function() return 2 end,
    }
end

local cursor = { 0, 0 }
function GetCursorPosition() return cursor[1], cursor[2] end

local made
local function newButton(kind, name, parent)
    local o = { kind = kind, name = name, parent = parent, scripts = {} }
    function o:SetScript(event, f) self.scripts[event] = f end
    function o:SetPoint(_, _, _, x, y) self.x, self.y = x, y end
    function o:Show() self.shown = true end
    function o:Hide()
        self.shown = false
        if self.scripts.OnHide then self.scripts.OnHide(self) end
    end
    for _, m in ipairs({ "SetSize", "SetFrameStrata", "SetFrameLevel", "RegisterForClicks", "RegisterForDrag", "SetHighlightTexture", "ClearAllPoints" }) do
        o[m] = function() end
    end
    function o:CreateTexture()
        local t = {}
        for _, m in ipairs({ "SetTexture", "SetSize", "SetPoint", "SetTexCoord" }) do t[m] = function() end end
        return t
    end
    made[#made + 1] = o
    return o
end

-- A fresh login with these saved variables. Returns ns; the buttons made are in `made`.
local toggled
local function login(saved, map)
    made, toggled, printed = {}, 0, {}
    WowFlipLedgerDB = saved
    Minimap = map
    local _, fire = T.stubFrames(newButton)
    local ns = T.load(ADDON_DIR, { "Core.lua", "Alerts.lua", "Minimap.lua" })
    ns.togglePanel = function() toggled = toggled + 1 end
    fire("PLAYER_LOGIN")
    return ns
end

local function near(got, want, label)
    check(got and math.abs(got - want) < 0.01, label .. " (got " .. tostring(got) .. ", want " .. want .. ")")
end

-- Click, tooltip, addon menu.
login({ hinted = true }, minimap())
eq(#made, 1, "one button at login")
local b = made[1]
eq(b.parent, Minimap, "it sits on the minimap")
check(b.shown, "shown by default")
near(b.x, 75 * math.cos(math.rad(210)), "default place, x")
near(b.y, 75 * math.sin(math.rad(210)), "default place, y")
b.scripts.OnClick(b)
eq(toggled, 1, "a click toggles the panel")
WowFlipLedger_OnAddonCompartmentClick("WowFlipLedger", "LeftButton")
eq(toggled, 2, "the addon menu entry toggles it too")
b.scripts.OnEnter(b)
check(tip.shown and tip.title == "WoW Flip Ledger", "tooltip on hover")
check(tip.lines[1]:find("No data yet", 1, true) ~= nil, "it says how old the data is")
b.scripts.OnLeave(b)
check(not tip.shown, "tooltip goes with the mouse")

-- Drag: the cursor is in screen pixels, the minimap's center in its own scale.
b.scripts.OnEnter(b)
b.scripts.OnDragStart(b)
check(not tip.shown, "dragging hides the tooltip")
cursor = { 1000, 1000 }
b.scripts.OnUpdate(b)
eq(WowFlipLedgerDB.minimapAngle, 90, "straight up is 90 degrees")
near(b.x, 0, "it follows the cursor, x")
near(b.y, 75, "it follows the cursor, y")
cursor = { 1000, 600 }
b.scripts.OnUpdate(b)
eq(WowFlipLedgerDB.minimapAngle, 270, "straight down is 270, never negative")
b.scripts.OnDragStop(b)
eq(b.scripts.OnUpdate, nil, "it stops following after the drag")

-- The place is kept over a login.
login(WowFlipLedgerDB, minimap())
near(made[1].y, -75, "the saved place is used at login")

-- Hide and show.
local cmd = SlashCmdList["WOWFLIPLEDGER"]
made[1].scripts.OnDragStart(made[1])
cmd("minimap")
check(not made[1].shown and WowFlipLedgerDB.minimapHidden, "/wfl minimap hides it")
eq(made[1].scripts.OnUpdate, nil, "hiding it ends a drag")
eq(#printed, 1, "and says how to get it back")
login(WowFlipLedgerDB, minimap())
eq(#made, 0, "hidden: no button at login")
SlashCmdList["WOWFLIPLEDGER"]("minimap")
check(#made == 1 and made[1].shown, "/wfl minimap shows it again")
eq(WowFlipLedgerDB.minimapHidden, nil, "nothing left saved once shown")

-- A client without a minimap.
login({ hinted = true }, nil)
eq(#made, 0, "no minimap, no button, no error")

T.done()
