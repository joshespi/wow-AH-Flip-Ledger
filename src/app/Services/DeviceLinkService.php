<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Connects a PC running the desktop app without the user handling a token. The app asks for a link
 * (start), opens the browser at /link/{code} where the signed-in user approves or cancels, and polls
 * claim() with its secret device code until it gets the token. Requests live in the cache for TTL
 * seconds. The token is made when it is claimed, so its plain text is never stored.
 */
class DeviceLinkService
{
    /** What a connected PC may do: send game files, and read what `/wfl import` carries. */
    public const ABILITIES = ['ingest', 'feed'];

    public const TTL = 600;

    /** Seconds the app waits between polls. */
    public const INTERVAL = 3;

    public const MAX_DEVICES = 10;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    /** No look-alikes (0 O, 1 I L), no vowels (no words). */
    private const ALPHABET = '23456789BCDFGHJKMNPQRSTVWXZ';

    /** @return array{device_code: string, user_code: string} */
    public function start(string $name): array
    {
        $device = Str::random(64);

        do {
            $code = $this->code();
            // add() fails when the code is taken.
        } while (! Cache::add(self::codeKey($code), [
            'name' => self::cleanName($name),
            'status' => self::PENDING,
            'expires_at' => time() + self::TTL,
        ], self::TTL));

        Cache::put(self::deviceKey($device), $code, self::TTL);

        return ['device_code' => $device, 'user_code' => $code];
    }

    /** The PC name waiting behind a code, or null when there is none to decide on. */
    public function pendingName(string $code): ?string
    {
        $link = $this->link($code);

        return ($link['status'] ?? null) === self::PENDING ? $link['name'] : null;
    }

    /**
     * @return string|null the PC's name, or null when the code is no longer pending
     *
     * @throws InvalidArgumentException
     */
    public function approve(User $user, string $code): ?string
    {
        $user->assertWritable();

        if ($user->tokens()->count() >= self::MAX_DEVICES) {
            throw new InvalidArgumentException('You already have '.self::MAX_DEVICES.' connected PCs. Disconnect one in Settings first.');
        }

        // The password fingerprint: a password changed before the app claims the token voids the approval.
        return $this->decide($code, ['status' => self::APPROVED, 'user_id' => $user->id, 'password' => sha1((string) $user->password)]);
    }

    public function cancel(User $user, string $code): ?string
    {
        $user->assertWritable();

        return $this->decide($code, ['status' => self::CANCELLED]);
    }

    /**
     * What the app's poll gets: a status, and once, when approved, the token.
     *
     * @return array{status: string, token?: string, user?: string}
     */
    public function claim(string $device): array
    {
        $code = Cache::get(self::deviceKey($device));

        if (! is_string($code)) {
            return ['status' => self::EXPIRED];
        }

        return $this->locked($code, function () use ($code, $device): array {
            $link = $this->link($code);
            $status = $link['status'] ?? self::EXPIRED;

            if ($status === self::PENDING) {
                return ['status' => $status];
            }

            // Decided: the answer is given once.
            Cache::forget(self::codeKey($code));
            Cache::forget(self::deviceKey($device));

            if ($status !== self::APPROVED) {
                return ['status' => $status];
            }

            // The row lock: a password change waits for the token and then deletes it, never misses it.
            return DB::transaction(function () use ($link): array {
                $user = User::whereKey($link['user_id'])->lockForUpdate()->first();

                if ($user === null || ! hash_equals($link['password'], sha1((string) $user->password))) {
                    return ['status' => self::EXPIRED];
                }

                return [
                    'status' => self::APPROVED,
                    'token' => $user->createToken($link['name'], self::ABILITIES)->plainTextToken,
                    'user' => $user->name,
                ];
            });
        });
    }

    /** @return bool false when it is not one of the user's PCs */
    public function disconnect(User $user, int $id): bool
    {
        $user->assertWritable();

        return $user->tokens()->whereKey($id)->delete() > 0;
    }

    /** Every connected PC has to connect again (the password changed). */
    public static function disconnectAll(User $user): void
    {
        $user->tokens()->delete();
    }

    /** @param  array<string, mixed>  $decision */
    private function decide(string $code, array $decision): ?string
    {
        $code = Str::upper($code);

        // Before the lock: whatever is in the address must not become a cache key.
        if (! self::isCode($code)) {
            return null;
        }

        return $this->locked($code, function () use ($code, $decision): ?string {
            $link = $this->link($code);

            if (($link['status'] ?? null) !== self::PENDING) {
                return null;
            }

            Cache::put(self::codeKey($code), $decision + $link, max(1, $link['expires_at'] - time()));

            return $link['name'];
        });
    }

    /** One decision or claim per code at a time. */
    private function locked(string $code, Closure $do): mixed
    {
        return Cache::lock('device-link-lock:'.$code, 10)->block(5, $do);
    }

    /** @return array<string, mixed>|null */
    private function link(string $code): ?array
    {
        $code = Str::upper($code);
        $link = self::isCode($code) ? Cache::get(self::codeKey($code)) : null;

        return is_array($link) ? $link : null;
    }

    private function code(): string
    {
        $pick = fn (int $n): string => implode('', array_map(fn () => self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)], range(1, $n)));

        return $pick(4).'-'.$pick(4);
    }

    private static function isCode(string $code): bool
    {
        return preg_match('/^[2-9A-Z]{4}-[2-9A-Z]{4}$/D', $code) === 1;
    }

    /** The app's words for itself, shown to the user before they approve: letters, digits and - _ . only. */
    private static function cleanName(string $name): string
    {
        $name = Str::limit(trim((string) preg_replace('/[^\p{L}\p{N}_.-]+/u', ' ', $name)), 30, '');

        return $name === '' ? 'Windows PC' : $name;
    }

    private static function codeKey(string $code): string
    {
        return 'device-link:'.$code;
    }

    /** Hashed: the device code is a secret and the cache is a table. */
    private static function deviceKey(string $device): string
    {
        return 'device-link-app:'.hash('sha256', $device);
    }
}
