<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\DB;

class AuthenticateAttendanceToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $secret = trim((string) config('services.attendance_api.secret', ''));

        if ($token === '' || $secret === '') {
            return response()->json(['message' => 'Token attendance tidak tersedia.'], 401);
        }

        [$encodedPayload, $signature] = array_pad(explode('.', $token, 2), 2, null);

        if ($encodedPayload === null || $signature === null) {
            return response()->json(['message' => 'Token attendance tidak valid.'], 401);
        }

        $expectedSignature = $this->base64UrlEncode(hash_hmac('sha256', $encodedPayload, $secret, true));

        if (! hash_equals($expectedSignature, $signature)) {
            return response()->json(['message' => 'Token attendance tidak valid.'], 401);
        }

        $decoded = $this->base64UrlDecode($encodedPayload);
        $payload = $decoded === false ? null : json_decode($decoded, true);

        if (! is_array($payload) || (int) ($payload['exp'] ?? 0) < now()->timestamp) {
            return response()->json(['message' => 'Token attendance sudah kedaluwarsa.'], 401);
        }

        $sourceUuid = trim((string) config('services.attendance_api.source_uuid', ''));

        if ($sourceUuid === '') {
            $sourceUuid = Uuid::uuid5(Uuid::NAMESPACE_URL, 'presensi-api:'.config('payroll.tenant_code'))->toString();
        }

        if (($payload['source'] ?? null) !== $sourceUuid || (string) $request->route('source') !== $sourceUuid) {
            return response()->json(['message' => 'Sumber payroll tidak cocok.'], 401);
        }

        if (($payload['db_code'] ?? null) !== config('payroll.tenant_code')) {
            return response()->json(['message' => 'Company attendance tidak cocok.'], 401);
        }

        if (
            DB::table('employee_migration_operations')
                ->where('source_nip', (int) ($payload['nip'] ?? 0))
                ->whereIn('status', ['presensi_committed', 'rollback_pending'])
                ->exists()
        ) {
            return response()->json([
                'message' => 'Karyawan sedang dipindahkan ke tenant lain. Silakan login ulang.',
            ], 409);
        }

        $request->attributes->set('attendance_nip', (int) ($payload['nip'] ?? 0));
        $request->attributes->set('presensi_claims', $payload);

        return $next($request);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string|false
    {
        $padding = strlen($value) % 4;

        if ($padding !== 0) {
            $value .= str_repeat('=', 4 - $padding);
        }

        return base64_decode(strtr($value, '-_', '+/'), true);
    }
}
