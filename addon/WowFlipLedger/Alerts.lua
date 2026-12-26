-- The login notice, and the /wfl command.
local ADDON, ns = ...

-- At login: a one-time hint without data, a warning when the data is old.
function ns.announce()
    local d = ns.db()
    local feed = ns.feed()

    if not feed then
        if not d.hinted then
            d.hinted = true
            ns.print("No ledger data yet. Upload your file on the site, then /wfl import. /wfl help lists commands.")
        end
        return
    end

    local age, stale = ns.stale()
    if stale then
        ns.print("Ledger data is " .. ns.ageText(age) .. ". Upload again and /wfl import for fresh numbers.")
    end
end

ns.on("PLAYER_LOGIN", function()
    -- Let the chat frame settle first.
    C_Timer.After(5, ns.announce)
end)

SLASH_WOWFLIPLEDGER1 = "/wfl"
SlashCmdList["WOWFLIPLEDGER"] = function(msg)
    msg = strlower(strtrim(msg or ""))

    if msg == "" then
        ns.togglePanel()
    elseif msg == "import" then
        ns.showImport()
    elseif msg == "support" then
        ns.showSupport()
    elseif msg == "minimap" then
        ns.toggleMinimap()
    elseif msg == "status" then
        ns.print((ns.freshness()))
    elseif msg == "scan" then
        ns.fullScanCommand()
    elseif msg == "recorder" then
        ns.print(ns.recorderStatus())
        ns.print(ns.priceStatus())
    else
        ns.print("/wfl opens the panel, /wfl import pastes your ledger from the site, /wfl status shows how old the data is, /wfl recorder shows what is being recorded.")
        ns.print("/wfl scan scans the whole auction house (Forever, while it is open). /wfl minimap hides or shows the minimap button. /wfl support shows Discord and donation links.")
        ns.print("Your buys and sales are saved at logout or /reload; upload that file on the site, then /wfl import. Records made since are added on top.")
    end
end
