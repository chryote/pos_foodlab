<?php

namespace App\Services;

use App\Models\IdempotencyKey;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Menjaga endpoint mutasi (pesanan POS, stok masuk, pengeluaran, dll.) agar pengiriman ulang
 * akibat timeout/jaringan/dobel-klik tidak mengeksekusi mutasi dua kali.
 */
class IdempotencyService
{
    public function extractKey(Request $request): ?string
    {
        $raw = $request->input('idempotency_key') ?? $request->header('X-Idempotency-Key');

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 100);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function hashPayload(array $payload): string
    {
        $normalized = $this->normalize($payload);

        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Cek cepat sebelum melakukan efek samping di luar transaksi (mis. unggah file).
     *
     * @param  array<string, mixed>  $payload
     * @return array{replayed: true, record: IdempotencyKey, response: array<string, mixed>}|null
     */
    public function findCompleted(string $scope, ?string $key, array $payload): ?array
    {
        if ($key === null) {
            return null;
        }

        $existing = IdempotencyKey::where('scope', $scope)
            ->where('key', $key)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->first();

        if (! $existing || $existing->status !== 'completed') {
            return null;
        }

        $hash = $this->hashPayload($payload);

        if ($existing->request_hash !== $hash) {
            throw new IdempotencyConflictException('Permintaan duplikat dengan isi berbeda terdeteksi. Muat ulang halaman sebelum mencoba lagi.');
        }

        return [
            'replayed' => true,
            'record' => $existing,
            'response' => $existing->response_data ?? [],
        ];
    }

    /**
     * Jalankan callback mutasi secara atomik dan idempoten di dalam transaksi DB.
     *
     * Callback boleh mengembalikan array terstruktur:
     * `['result' => mixed, 'resource_type' => ?string, 'resource_id' => ?int, 'response' => array]`
     * atau nilai mentah apa pun.
     *
     * @param  array<string, mixed>  $payload
     * @return array{replayed: bool, result: mixed, response: array<string, mixed>}
     */
    public function run(string $scope, ?string $key, array $payload, callable $callback, int $ttlHours = 24): array
    {
        if ($key === null) {
            $unpacked = $this->unpack(DB::transaction(fn () => $callback()));

            return [
                'replayed' => false,
                'result' => $unpacked['result'],
                'response' => $unpacked['response'],
            ];
        }

        if ($completed = $this->findCompleted($scope, $key, $payload)) {
            return [
                'replayed' => true,
                'result' => null,
                'response' => $completed['response'],
            ];
        }

        $hash = $this->hashPayload($payload);

        try {
            $outcome = DB::transaction(function () use ($scope, $key, $hash, $callback, $ttlHours) {
                IdempotencyKey::where('scope', $scope)
                    ->where('key', $key)
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '<=', now())
                    ->delete();

                $record = IdempotencyKey::create([
                    'scope' => $scope,
                    'key' => $key,
                    'request_hash' => $hash,
                    'status' => 'processing',
                    'expires_at' => now()->addHours($ttlHours),
                ]);

                $raw = $callback();
                $unpacked = $this->unpack($raw);

                $record->update([
                    'status' => 'completed',
                    'resource_type' => $unpacked['resource_type'] ?? null,
                    'resource_id' => $unpacked['resource_id'] ?? null,
                    'response_data' => $unpacked['response'],
                ]);

                return $unpacked;
            });

            return [
                'replayed' => false,
                'result' => $outcome['result'],
                'response' => $outcome['response'],
            ];
        } catch (UniqueConstraintViolationException|QueryException $e) {
            if (! $this->isDuplicateKeyError($e, $scope, $key)) {
                throw $e;
            }

            $existing = IdempotencyKey::where('scope', $scope)->where('key', $key)->first();

            if (! $existing || $existing->status !== 'completed') {
                throw new IdempotencyConflictException('Permintaan sebelumnya masih diproses. Tunggu sebentar lalu periksa hasilnya.');
            }

            if ($existing->request_hash !== $hash) {
                throw new IdempotencyConflictException('Permintaan duplikat dengan isi berbeda terdeteksi. Muat ulang halaman sebelum mencoba lagi.');
            }

            return [
                'replayed' => true,
                'result' => null,
                'response' => $existing->response_data ?? [],
            ];
        }
    }

    /**
     * @return array{result: mixed, resource_type: ?string, resource_id: ?int, response: array<string, mixed>}
     */
    private function unpack(mixed $raw): array
    {
        if (is_array($raw) && array_key_exists('result', $raw) && array_key_exists('response', $raw)) {
            return [
                'result' => $raw['result'],
                'resource_type' => $raw['resource_type'] ?? null,
                'resource_id' => $raw['resource_id'] ?? null,
                'response' => is_array($raw['response']) ? $raw['response'] : [],
            ];
        }

        return [
            'result' => $raw,
            'resource_type' => null,
            'resource_id' => null,
            'response' => [],
        ];
    }

    private function isDuplicateKeyError(QueryException $e, string $scope, string $key): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;

        if ($e instanceof UniqueConstraintViolationException || $sqlState === '23000' || $driverCode === 1062) {
            return str_contains($e->getMessage(), 'idempotency_keys_scope_key_unique')
                || IdempotencyKey::where('scope', $scope)->where('key', $key)->exists();
        }

        return false;
    }

    private function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn ($item) => $this->normalize($item), $value);
        }

        ksort($value);

        foreach ($value as $k => $v) {
            $value[$k] = $this->normalize($v);
        }

        return $value;
    }
}
