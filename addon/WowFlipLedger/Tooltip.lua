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

    local vendor
    if type(data.lines) == "table" and Enum and Enum.TooltipDataLineType then
        for _, line in ipairs(data.lines) do
            if line.type == Enum.TooltipDataLineType.SellPrice then
                vendor = ns.vendorLine(data.id, line.price)
                break
            end
        end
    end

    local lines = ns.tooltipLines(data.id)
    if not vendor and not lines then
        return
    end

    tooltip:AddLine(" ")

    local function double(l)
        local c = ns.color(l[3])
        tooltip:AddDoubleLine(l[1], l[2], 0.8, 0.8, 0.8, c[1], c[2], c[3])
    end

    if vendor then
        double(vendor)
    end

    if lines then
        tooltip:AddLine("WoW Flip Ledger", unpack(ns.COLOR.blue))
        for _, l in ipairs(lines) do
            double(l)
        end
    end
end

if TooltipDataProcessor and TooltipDataProcessor.AddTooltipPostCall and Enum and Enum.TooltipDataType then
    TooltipDataProcessor.AddTooltipPostCall(Enum.TooltipDataType.Item, onTooltip)
end

ns.onTooltip = onTooltip
