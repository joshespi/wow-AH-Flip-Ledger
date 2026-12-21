-- Shared check helpers for the addon test scripts: local T = dofile("addon/tests/harness.lua").
local T = { checks = 0, failures = 0, print = print }

function T.check(cond, label)
    T.checks = T.checks + 1
    if not cond then
        T.failures = T.failures + 1
        T.print("FAIL: " .. label)
    end
end

function T.eq(got, want, label)
    T.check(got == want, label .. " (got " .. tostring(got) .. ", want " .. tostring(want) .. ")")
end

-- Loads the addon files in order with the addon name and one shared table, the way WoW does.
-- Returns the table.
function T.load(dir, files)
    local ns = {}
    for _, file in ipairs(files) do
        assert(loadfile(dir .. "/" .. file))("WowFlipLedger", ns)
    end
    return ns
end

-- Stubs the clock (T.now, settable) and C_Timer, which runs its callback at once.
T.now = 1700000000
function T.stubClock()
    function time() return T.now end
    C_Timer = { After = function(_, f) f() end }
end

-- Stubs an event frame: CreateFrame returns one shared frame that records RegisterEvent
-- (frame.registered) and keeps SetScript handlers as frame[name]. `later` (optional) is called
-- for every CreateFrame after the first, for tests that build other frames.
-- Returns the frame and fire(event, ...), which runs its OnEvent.
function T.stubFrames(later)
    local frame = { registered = {} }
    function frame:RegisterEvent(e) self.registered[e] = true end
    function frame:SetScript(name, f) self[name] = f end
    local first = true
    function CreateFrame(...)
        if first or not later then
            first = false
            return frame
        end
        return later(...)
    end
    return frame, function(event, ...) frame.OnEvent(frame, event, ...) end
end

-- hooksecurefunc([table,] name, fn): wraps the original; fn runs after it with the same args.
-- Called with no name it does nothing.
function T.stubHooks()
    function hooksecurefunc(a, b, c)
        if a == nil then return end
        local tbl, name, fn = _G, a, b
        if type(a) == "table" then tbl, name, fn = a, b, c end
        local orig = tbl[name]
        tbl[name] = function(...)
            local r = orig(...)
            fn(...)
            return r
        end
    end
end

-- GetCoinTextureString as plain text: 12g34s56c.
function T.stubCoins()
    function GetCoinTextureString(n)
        return string.format("%dg%02ds%02dc", math.floor(n / 10000), math.floor(n / 100) % 100, n % 100)
    end
end

-- Prints the summary and exits non-zero on any failure.
function T.done()
    T.print(string.format("%d checks, %d failed", T.checks, T.failures))
    os.exit(T.failures == 0 and 0 or 1)
end

return T
