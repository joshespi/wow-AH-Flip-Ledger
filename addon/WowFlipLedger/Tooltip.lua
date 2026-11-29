-- Adds ledger lines to item tooltips (bags, AH, links).
local ADDON, ns = ...

local function onTooltip(tooltip, data)
    if not tooltip or not data or not data.id then
        return
    end
    -- Restricted values (instances, combat) cannot be used as table keys.
    if issecretvalue and issecretvalue(data.id) then
        return
    end

    -- The game's Sell Price line is missing on AH listings: add the unit price there. A Sell
    -- Price line without a price gets nothing.
    local sellLine, stackTotal = false, nil
    if type(data.lines) == "table" and Enum and Enum.TooltipDataLineType then
        for _, line in ipairs(data.lines) do
            if line.type == Enum.TooltipDataLineType.SellPrice then
                sellLine, stackTotal = true, type(line.price) == "number" and line.price or nil
                break
            end
        end
    end
    local vendor = nil
    if not sellLine or stackTotal then
        vendor = ns.vendorLine(data.id, stackTotal)
    end

    local lines = ns.tooltipLines(data.id)
    if not vendor and not lines then
        return
    end

    tooltip:AddLine(" ")

    local label = ns.COLOR.label
    local function double(l, indent)
        local c = ns.color(l[3])
        tooltip:AddDoubleLine((indent or "") .. l[1], l[2], label[1], label[2], label[3], c[1], c[2], c[3])
    end

    if vendor then
        double(vendor)
    end

    if lines then
        tooltip:AddLine("WoW Flip Ledger", unpack(ns.COLOR.gold))
        local group = "position"
        for _, l in ipairs(lines) do
            -- Own records get a subheading so "Sold"/"Bought" read as yours, not the market's.
            if l[4] == "history" and group ~= "history" then
                group = "history"
                tooltip:AddLine("  Your AH history", unpack(ns.COLOR.subhead))
            end
            double(l, group == "history" and "    " or "  ")
        end
    end
end

if TooltipDataProcessor and TooltipDataProcessor.AddTooltipPostCall and Enum and Enum.TooltipDataType then
    TooltipDataProcessor.AddTooltipPostCall(Enum.TooltipDataType.Item, onTooltip)
end

ns.onTooltip = onTooltip
