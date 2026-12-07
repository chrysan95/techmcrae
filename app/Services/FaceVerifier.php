<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FaceVerifier
{
    private const SESSION_KEY = 'face_challenge';

    // ================================================================
    //  LIVENESS CHALLENGE (random head-turn direction, single use)
    // ================================================================
    public function issueChallenge(Request $request): array
    {
        $challenge = [
            'nonce'      => Str::random(40),
            'direction'  => random_int(0, 1) ? 'left' : 'right',
            'expires_at' => now()->addSeconds(config('services.face.challenge_ttl'))->timestamp,
        ];
        $request->session()->put(self::SESSION_KEY, $challenge);

        return ['nonce' => $challenge['nonce'], 'direction' => $challenge['direction']];
    }

    public function consumeChallenge(Request $request, ?string $nonce): string
    {
        $challenge = $request->session()->pull(self::SESSION_KEY);

        if (!$challenge || !$nonce || !hash_equals($challenge['nonce'], $nonce)) {
            throw new FaceCheckFailed('Camera check is invalid. Please try again.');
        }
        if (now()->timestamp > $challenge['expires_at']) {
            throw new FaceCheckFailed('Camera check expired. Please try again.');
        }

        return $challenge['direction'];
    }

    // ================================================================
    //  FACE SERVICE (images -> 128-d embeddings + head pose)
    // ================================================================
    /** @param UploadedFile[] $files */
    public function analyze(array $files): array
    {
        $http = Http::withHeaders(['X-Service-Token' => (string) config('services.face.token')])
            ->timeout(config('services.face.timeout'))
            ->acceptJson();

        foreach (array_values($files) as $i => $file) {
            $http = $http->attach('frames', file_get_contents($file->getRealPath()), "frame{$i}.jpg");
        }

        try {
            $response = $http->post(rtrim(config('services.face.url'), '/') . '/analyze');
        } catch (ConnectionException $e) {
            Log::error('Face service unreachable', ['error' => $e->getMessage()]);
            throw new FaceCheckFailed('Face verification is unavailable right now. Please try again shortly.', 503);
        }

        if (!$response->successful()) {
            Log::error('Face service error', ['status' => $response->status(), 'body' => $response->body()]);
            throw new FaceCheckFailed('Face verification is unavailable right now. Please try again shortly.', 503);
        }

        return $response->json('frames', []);
    }

    public function assertLive(array $frames, string $direction): void
    {
        $cfg = config('services.face');

        foreach ($frames as $f) {
            $count = (int) ($f['faces'] ?? 0);
            if ($count === 0) throw new FaceCheckFailed('No face detected. Face the camera in good lighting.');
            if ($count > 1)   throw new FaceCheckFailed('More than one face in view. Only you should be in the frame.');
            if (($f['face_ratio'] ?? 0) < $cfg['min_face_ratio']) {
                throw new FaceCheckFailed('Move closer to the camera.');
            }
        }

        $turn  = $frames[count($frames) - 1];
        $front = array_slice($frames, 0, -1);

        foreach ($front as $f) {
            if (abs($f['yaw']) > $cfg['front_max_yaw']) {
                throw new FaceCheckFailed('Look straight at the camera for the first photo.');
            }
        }

        $turnedOk = $direction === 'left'
            ? $turn['yaw'] >= $cfg['turn_min_yaw']
            : $turn['yaw'] <= -$cfg['turn_min_yaw'];

        if (!$turnedOk) {
            throw new FaceCheckFailed("Liveness check failed. Turn your head to the {$direction} when asked.");
        }

        if (self::cosine($front[0]['embedding'], $turn['embedding']) < $cfg['same_person_min_sim']) {
            throw new FaceCheckFailed('The photos do not look like the same person. Please try again.');
        }
    }

    // ================================================================
    //  VECTOR SEARCH (pgvector, cosine distance, HNSW index)
    // ================================================================
    public function nearest(array $embedding, int $k = 5, ?string $excludeEmployee = null): array
    {
        $vec = self::toVector($embedding);

        if ($excludeEmployee) {
            return DB::select(
                'SELECT employee_id, embedding <=> CAST(? AS vector) AS distance
                   FROM face_embeddings
                  WHERE employee_id <> ?
               ORDER BY embedding <=> CAST(? AS vector)
                  LIMIT ?',
                [$vec, $excludeEmployee, $vec, $k]
            );
        }

        return DB::select(
            'SELECT employee_id, embedding <=> CAST(? AS vector) AS distance
               FROM face_embeddings
           ORDER BY embedding <=> CAST(? AS vector)
              LIMIT ?',
            [$vec, $vec, $k]
        );
    }

    public function verify(Request $request, string $employeeId): array
    {
        $direction = $this->consumeChallenge($request, $request->input('nonce'));
        $frames    = $this->analyze($request->file('frames'));

        if (count($frames) !== 2) throw new FaceCheckFailed('Two photos are required.');
        $this->assertLive($frames, $direction);

        $hits = $this->nearest($frames[0]['embedding']);
        $best = $hits[0] ?? null;
        $max  = config('services.face.match_max_distance');

        if (!$best || (float) $best->distance > $max) {
            Log::warning('Face not recognised', ['employee_id' => $employeeId, 'best' => $best]);
            throw new FaceCheckFailed("We couldn't recognise your face. Try again with better lighting.");
        }

        if ($best->employee_id !== $employeeId) {
            Log::warning('Face matched a different employee', [
                'account'  => $employeeId,
                'matched'  => $best->employee_id,
                'distance' => (float) $best->distance,
            ]);
            throw new FaceCheckFailed('This face does not match your account.');
        }

        return [
            'distance'   => round((float) $best->distance, 4),
            'matched'    => $best->employee_id,
            'borderline' => (float) $best->distance > $max * 0.85,
        ];
    }

    public function enroll(Request $request, string $employeeId): int
    {
        if ($this->isEnrolled($employeeId)) {
            throw new FaceCheckFailed('Your face is already registered. Ask an admin to reset it.', 409);
        }

        $direction = $this->consumeChallenge($request, $request->input('nonce'));
        $frames    = $this->analyze($request->file('frames'));
        $expected  = config('services.face.enroll_frames') + 1;

        if (count($frames) !== $expected) throw new FaceCheckFailed("{$expected} photos are required.");
        $this->assertLive($frames, $direction);

        $front = array_slice($frames, 0, -1);
        foreach ($front as $f) {
            if (self::cosine($front[0]['embedding'], $f['embedding']) < 0.5) {
                throw new FaceCheckFailed('Keep still while the photos are taken.');
            }
        }

        $max = config('services.face.match_max_distance');
        foreach ($front as $f) {
            $other = $this->nearest($f['embedding'], 1, $employeeId)[0] ?? null;
            if ($other && (float) $other->distance <= $max) {
                Log::warning('Enrollment blocked: face already registered', [
                    'account' => $employeeId, 'matched' => $other->employee_id, 'distance' => (float) $other->distance,
                ]);
                throw new FaceCheckFailed('This face is already registered to another account.');
            }
        }

        DB::transaction(function () use ($front, $employeeId) {
            foreach ($front as $f) {
                DB::insert(
                    'INSERT INTO face_embeddings (employee_id, embedding) VALUES (?, CAST(? AS vector))',
                    [$employeeId, self::toVector($f['embedding'])]
                );
            }
        });

        return count($front);
    }

    public function isEnrolled(string $employeeId): bool
    {
        return DB::table('face_embeddings')->where('employee_id', $employeeId)->exists();
    }

    // ================================================================
    //  LOCATION (geofence for Work From Office)
    // ================================================================
    public function checkLocation(Request $request, string $type): array
    {
        $cfg = config('services.office');
        $lat = $request->filled('lat') ? (float) $request->input('lat') : null;
        $lng = $request->filled('lng') ? (float) $request->input('lng') : null;
        $acc = $request->filled('accuracy') ? (float) $request->input('accuracy') : null;

        $distance = ($lat !== null && $lng !== null)
            ? (int) round(self::haversine($lat, $lng, $cfg['lat'], $cfg['lng']))
            : null;

        if ($type === 'WFO' && $cfg['geofence']) {
            if ($distance === null) {
                throw new FaceCheckFailed('Turn on location to clock in from the office.');
            }
            if ($acc !== null && $acc > $cfg['max_accuracy_m']) {
                throw new FaceCheckFailed('Your location is not precise enough. Move near a window and try again.');
            }
            if ($distance > $cfg['radius_m']) {
                throw new FaceCheckFailed("You are {$distance} m from the office. Choose Work From Home or move closer.");
            }
        }

        return ['lat' => $lat, 'lng' => $lng, 'accuracy' => $acc, 'office_distance' => $distance];
    }

    // ================================================================
    //  HELPERS
    // ================================================================
    public static function toVector(array $embedding): string
    {
        return '[' . implode(',', array_map(fn ($v) => sprintf('%.7F', $v), $embedding)) . ']';
    }

    public static function cosine(array $a, array $b): float
    {
        $dot = $na = $nb = 0.0;
        foreach ($a as $i => $v) {
            $dot += $v * $b[$i];
            $na  += $v * $v;
            $nb  += $b[$i] * $b[$i];
        }
        return ($na > 0 && $nb > 0) ? $dot / (sqrt($na) * sqrt($nb)) : 0.0;
    }

    public static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r    = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a    = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * $r * asin(min(1, sqrt($a)));
    }
}