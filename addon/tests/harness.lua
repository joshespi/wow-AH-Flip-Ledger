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

-- Writes saved variables to a file the way WoW does.
local function dump(v, indent)
    indent = indent or ""
    if type(v) == "string" then
        return string.format("%q", v):gsub("\\\n", "\\n")
    elseif type(v) ~= "table" then
        return tostring(v)
    end

    local out, n = { "{" }, 0
    local keys = {}
    for k in pairs(v) do keys[#keys + 1] = k end
    table.sort(keys, function(a, b)
        if type(a) == "number" and type(b) == "number" then return a < b end
        return tostring(a) < tostring(b)
    end)

    local array = #v > 0
    for _, k in ipairs(keys) do
        n = n + 1
        if array then
            out[#out + 1] = indent .. "\t" .. dump(v[k], indent .. "\t") .. ", -- [" .. n .. "]"
        else
            local key = type(k) == "string" and string.format("[%q]", k) or "[" .. k .. "]"
            out[#out + 1] = indent .. "\t" .. key .. " = " .. dump(v[k], indent .. "\t") .. ","
        end
    end
    out[#out + 1] = indent .. "}"
    return table.concat(out, "\n")
end

function T.writeSaved(path, d)
    local f = assert(io.open(path, "w"))
    f:write("WowFlipLedgerDB = ", dump(d), "\n")
    f:close()
end

-- Prints the summary and exits non-zero on any failure.
function T.done()
    T.print(string.format("%d checks, %d failed", T.checks, T.failures))
    os.exit(T.failures == 0 and 0 or 1)
end

return T
