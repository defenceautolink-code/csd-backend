<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class ActivityLog extends Model
{
    use HasFactory;

    protected $table = 'activity_logs';

    protected $fillable = [
        'user_id',
        'module',
        'action',
        'detail',
        'ip_address',
    ];

    protected $appends = [
        'formatted_time',
    ];

    /**
     * Relationship: The user who performed this activity
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * Timestamp formatted in Indian Standard Time (IST)
     */
    public function getFormattedTimeAttribute(): string
    {
        return $this->created_at ? $this->created_at->timezone('Asia/Kolkata')->format('d M Y, h:i:s A') : '-';
    }

    /**
     * Extract real client IP address (preferring public IPv4 behind proxies/CDNs).
     */
    public static function getClientIpv4(?Request $request = null): string
    {
        $req = $request ?? request();

        $rawCandidates = [];

        // Check standard CDN / reverse-proxy headers in priority order
        $headerNames = [
            'CF-Connecting-IP',
            'True-Client-IP',
            'X-Real-IP',
            'X-Client-IP',
            'X-Forwarded-For',
            'X-Forwarded',
            'Forwarded-For',
        ];

        foreach ($headerNames as $header) {
            $val = $req->headers->get($header);
            if (is_string($val) && trim($val) !== '') {
                foreach (explode(',', $val) as $part) {
                    $rawCandidates[] = $part;
                }
            }
        }

        // Parse RFC 7239 Forwarded header (e.g. "for=1.2.3.4;proto=https")
        $forwarded = $req->headers->get('Forwarded');
        if (is_string($forwarded) && trim($forwarded) !== '') {
            if (preg_match_all('/for=(?:"?\[?([^;,"\]]+)\]?"?)/i', $forwarded, $matches)) {
                foreach ($matches[1] as $match) {
                    $rawCandidates[] = $match;
                }
            }
        }

        // Include Laravel-resolved IPs and direct socket REMOTE_ADDR as fallbacks
        foreach ((array) $req->getClientIps() as $clientIp) {
            $rawCandidates[] = $clientIp;
        }
        if ($req->ip()) {
            $rawCandidates[] = $req->ip();
        }
        if ($req->server('REMOTE_ADDR')) {
            $rawCandidates[] = $req->server('REMOTE_ADDR');
        }

        $normalized = [];
        foreach ($rawCandidates as $candidate) {
            $clean = self::normalizeIpCandidate((string) $candidate);
            if ($clean !== null && !in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        // Priority 1: First valid public IPv4
        foreach ($normalized as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $ip;
            }
        }

        // Priority 2: First valid non-loopback IPv4 (e.g. LAN testing)
        foreach ($normalized as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $ip !== '127.0.0.1') {
                return $ip;
            }
        }

        // Priority 3: Validated public IPv4 from X-Client-IPv4 fallback ONLY when the
        // server connection arrived over a public IPv6 address (dual-stack mobile/ISP)
        $hasPublicIpv6 = false;
        foreach ($normalized as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                $hasPublicIpv6 = true;
                break;
            }
        }
        if ($hasPublicIpv6) {
            $clientIpv4Header = self::normalizeIpCandidate((string) $req->headers->get('X-Client-IPv4', ''));
            if (
                $clientIpv4Header !== null &&
                filter_var($clientIpv4Header, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
            ) {
                return $clientIpv4Header;
            }
        }

        // Priority 4: First valid public IPv6 (when mobile/ISP is IPv6-only so devices stay distinct)
        foreach ($normalized as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return substr($ip, 0, 45);
            }
        }

        // Priority 5: Any remaining valid IP (e.g. localhost 127.0.0.1)
        foreach ($normalized as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return substr($ip, 0, 45);
            }
        }

        return '127.0.0.1';
    }

    /**
     * Normalize raw IP token (strip port/brackets, map IPv6 loopback and IPv4-mapped IPv6 to IPv4).
     */
    private static function normalizeIpCandidate(string $raw): ?string
    {
        $ip = trim($raw, " \t\n\r\0\x0B\"'");
        if ($ip === '') {
            return null;
        }

        // Handle bracketed IPv6 with optional port: [2001:db8::1]:1234
        if (str_starts_with($ip, '[')) {
            $endBracket = strpos($ip, ']');
            if ($endBracket !== false) {
                $ip = substr($ip, 1, $endBracket - 1);
            }
        } elseif (substr_count($ip, ':') === 1 && str_contains($ip, '.')) {
            // IPv4 with port: 192.0.2.1:54321
            $ip = explode(':', $ip, 2)[0];
        }

        if ($ip === '::1' || $ip === '0:0:0:0:0:0:0:1') {
            return '127.0.0.1';
        }

        // Convert IPv4-mapped IPv6 (::ffff:192.0.2.1 or ::ffff:c000:0201) to dotted IPv4
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16) {
            $prefix = substr($packed, 0, 12);
            if ($prefix === str_repeat("\x00", 10) . "\xff\xff") {
                $ipv4 = @inet_ntop(substr($packed, 12, 4));
                if ($ipv4 !== false) {
                    return $ipv4;
                }
            }
        }

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    /**
     * Helper to easily record an activity log anywhere in the backend
     *
     * @param array $data
     * @return ActivityLog|null
     */
    public static function record(array $data)
    {
        try {
            $userId = $data['user_id'] ?? (auth('sanctum')->id() ?? auth()->id() ?? request()->user('sanctum')?->id);

            return self::create([
                'user_id' => $userId,
                'module' => $data['module'] ?? 'General',
                'action' => strtolower($data['action'] ?? 'other'),
                'detail' => $data['detail'] ?? ($data['description'] ?? null),
                'ip_address' => $data['ip_address'] ?? self::getClientIpv4(),
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('ActivityLog recording failed: ' . $e->getMessage());
            return null;
        }
    }
}
