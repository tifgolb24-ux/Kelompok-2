<?php

namespace App\Services;

use App\Exceptions\FaceRecognitionApiException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FaceRecognitionApi
{
    private const BLUR_CONSENSUS_MIN_FRAMES = 3;
    private const BLUR_CONSENSUS_MIN_MARGIN = 2;

    private function baseUrl(): string
    {
        $url = trim((string) config('services.bisagym_face.url'));

        if ($url === '') {
            throw new FaceRecognitionApiException('URL API biometrik belum dikonfigurasi.');
        }

        if (app()->environment('production')) {
            $scheme = parse_url($url, PHP_URL_SCHEME);
            $host = parse_url($url, PHP_URL_HOST);
            if ($scheme !== 'https' || ! is_string($host)
                || in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true)) {
                throw new FaceRecognitionApiException(
                    'Production harus menggunakan URL HTTPS API biometrik yang dapat dijangkau server.',
                );
            }
        }

        return rtrim($url, '/');
    }

    public function isConfigured(): bool
    {
        return filled(config('services.bisagym_face.email'))
            && filled(config('services.bisagym_face.password'))
            && filled(config('services.bisagym_face.url'));
    }

    public function isReady(): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        try {
            $health = $this->modelStatus();

            return ($health['status'] ?? null) === 'ready'
                && ($health['engine'] ?? null) === 'opencv_sface';
        } catch (FaceRecognitionApiException) {
            return false;
        }
    }

    public function modelStatus(): array
    {
        try {
            $response = Http::connectTimeout(3)
                ->timeout(5)
                ->get($this->baseUrl().'/health/model');
        } catch (ConnectionException $exception) {
            throw new FaceRecognitionApiException(
                'API biometrik tidak dapat dihubungi. Pastikan service biometrik (bisagym-api) berjalan.',
                503,
                'BIOMETRIC_API_UNAVAILABLE',
                $exception,
            );
        }

        if (! $response->successful()) {
            throw new FaceRecognitionApiException(
                'Model wajah API belum siap. Periksa status service biometrik.',
                503,
                'FACE_MODEL_UNAVAILABLE',
            );
        }

        return $response->json() ?? [];
    }

    public function findOrCreateMember(array $member): string
    {
        $branchId = $this->branchId();
        $query = http_build_query([
            'search' => $member['member_code'],
            'branch_id' => $branchId,
            'limit' => 200,
        ]);
        $items = $this->request('GET', '/members?'.$query)['items'] ?? [];
        $matching = array_values(array_filter(
            $items,
            fn (array $item): bool => ($item['member_code'] ?? null) === $member['member_code']
        ));

        if (count($matching) > 1) {
            throw new FaceRecognitionApiException(
                'Kode member ini tercatat lebih dari sekali di API biometrik. Hubungi administrator.',
                409,
                'AMBIGUOUS_MEMBER_MAPPING',
            );
        }

        if ($matching !== []) {
            if (mb_strtolower(trim($matching[0]['full_name'] ?? '')) !== mb_strtolower(trim($member['full_name']))) {
                throw new FaceRecognitionApiException(
                    'Kode member sudah digunakan oleh nama berbeda di API biometrik. Periksa pemetaan member.',
                    409,
                    'MEMBER_MAPPING_CONFLICT',
                );
            }

            return $matching[0]['id'];
        }

        $created = $this->request('POST', '/members', [
            'branch_id' => $branchId,
            'member_code' => $member['member_code'],
            'full_name' => $member['full_name'],
            'email' => $member['email'],
            'phone' => $member['phone'],
            'date_of_birth' => $member['date_of_birth'],
            'gender' => $member['gender'],
            'address' => $member['address'],
            'status' => $member['status'] === 'active' ? 'ACTIVE' : 'INACTIVE',
        ]);

        return $created['id'];
    }

    public function createConsent(string $memberId, string $operatorReference): array
    {
        return $this->request('POST', "/members/{$memberId}/biometric-consents", [
            'consent_version' => 'v2.1',
            'capture_purpose' => 'Kontrol akses gym',
            'retention_policy' => 'Template wajah disimpan sampai persetujuan dicabut; gambar mentah diproses sesaat dan tidak disimpan.',
            'signature_reference' => $operatorReference,
        ]);
    }

    public function startEnrollment(string $memberId): array
    {
        return $this->request('POST', '/enrollments/sessions', ['member_id' => $memberId]);
    }

    public function uploadSample(string $sessionId, string $pose, string $image): array
    {
        return $this->request(
            'POST',
            '/enrollments/sessions/'.$sessionId.'/samples?'.http_build_query(['pose_type' => $pose]),
            $image,
            'image/jpeg',
        );
    }

    /**
     * @param list<string> $images
     */
    public function uploadSampleBatch(string $sessionId, string $pose, array $images): array
    {
        $attachments = [];
        foreach ($images as $index => $image) {
            $attachments[] = [
                'contents' => $image,
                'filename' => 'enrollment-'.($index + 1).'.jpg',
            ];
        }

        return $this->request(
            'POST',
            '/enrollments/sessions/'.$sessionId.'/samples?'.http_build_query(['pose_type' => $pose]),
            attachments: $attachments,
        );
    }

    public function completeEnrollment(string $sessionId): array
    {
        return $this->request('POST', "/enrollments/sessions/{$sessionId}/complete");
    }

    public function faceProfileStatus(string $memberId): array
    {
        return $this->request('GET', "/members/{$memberId}/face-profile/status");
    }

    public function revokeFaceProfile(string $memberId, string $reason): void
    {
        $this->request(
            'DELETE',
            '/members/'.$memberId.'/face-profile?'.http_build_query(['reason' => $reason]),
        );
    }

    public function revokeActiveConsents(string $memberId, string $reason): void
    {
        $consents = $this->request('GET', "/members/{$memberId}/biometric-consents")['items'] ?? [];
        foreach ($consents as $consent) {
            if (($consent['revoked_at'] ?? null) === null) {
                $this->request(
                    'POST',
                    '/biometric-consents/'.$consent['id'].'/revoke',
                    ['reason' => $reason],
                );
            }
        }
    }

    public function analyzeLiveCameraFrame(string $imageBytes, ?string $branchId = null): array
    {
        $branchId = $branchId ?: $this->branchId();

        return $this->request(
            'POST',
            '/live-camera/frames?'.http_build_query(['branch_id' => $branchId]),
            $imageBytes,
            'image/jpeg',
        );
    }

    /**
     * @param list<string> $imageCandidates
     */
    public function verifyLiveCameraSequence(array $imageCandidates): array
    {
        $attachments = [];
        foreach ($imageCandidates as $index => $image) {
            $attachments[] = [
                'contents' => $image,
                'filename' => 'liveness-'.($index + 1).'.jpg',
            ];
        }

        return $this->request(
            'POST',
            '/live-camera/sequence?'.http_build_query(['branch_id' => $this->branchId()]),
            attachments: $attachments,
        );
    }

    /**
     * @param list<string> $imageCandidates
     * @return array{analysis: array, image: string, frame_diagnostics: list<array{
     *     frame: int, face_count: int, quality_score: float|null, reason_code: string|null,
     *     blur_ratio: float|null, face_width: int|null, face_height: int|null,
     *     selected: bool, consensus_frames?: int
     * }>}
     */
    public function analyzeBestLiveCameraFrame(
        array $imageCandidates,
        bool $allowBlurConsensus = false,
    ): array
    {
        $best = null;
        $bestRank = [-1, -1.0];
        $bestFrameNumber = null;
        $bestRegisteredFrame = null;
        $bestRegisteredQuality = -1.0;
        $candidateError = null;
        $frameDiagnostics = [];
        $blurCandidateVotes = [];
        $blurCandidateFrames = [];
        $blurCandidateFingerprints = [];
        $hasClearIdentityConflict = false;
        $consensusFrameCount = null;

        foreach ($imageCandidates as $image) {
            $frameNumber = count($frameDiagnostics) + 1;
            try {
                $analysis = $this->analyzeLiveCameraFrame($image);
            } catch (FaceRecognitionApiException $exception) {
                if ($exception->status !== 422) {
                    throw $exception;
                }
                $candidateError ??= $exception;
                $frameDiagnostics[] = [
                    'frame' => $frameNumber,
                    'face_count' => 0,
                    'quality_score' => null,
                    'blur_ratio' => null,
                    'reason_code' => $exception->apiCode ?: 'FRAME_ANALYSIS_FAILED',
                    'face_width' => null,
                    'face_height' => null,
                    'selected' => false,
                ];
                continue;
            }

            $faces = $analysis['faces'] ?? [];
            $faceCount = count($faces);
            $face = $faces[0] ?? [];
            $boundingBox = $face['bounding_box'] ?? [];
            $frameDiagnostics[] = [
                'frame' => $frameNumber,
                'face_count' => $faceCount,
                'quality_score' => isset($face['quality_score']) ? (float) $face['quality_score'] : null,
                'blur_ratio' => isset($face['blur_ratio']) ? (float) $face['blur_ratio'] : null,
                'reason_code' => $face['reason_code']
                    ?? ($faceCount === 0 ? 'NO_FACE' : ($faceCount > 1 ? 'MULTIPLE_FACES' : null)),
                'face_width' => isset($boundingBox['width']) ? (int) $boundingBox['width'] : null,
                'face_height' => isset($boundingBox['height']) ? (int) $boundingBox['height'] : null,
                'selected' => false,
            ];
            $rank = $faceCount === 1
                ? [
                    2,
                    (float) ($face['quality_score'] ?? 0),
                    (float) ($face['blur_ratio'] ?? 0),
                ]
                : ($faceCount > 1 ? [1, (float) $faceCount, 0.0] : [0, 0.0, 0.0]);

            if ($faceCount === 1) {
                $qualityScore = (float) ($face['quality_score'] ?? 0);
                $reasonCode = $face['reason_code'] ?? null;
                $matchedMember = $face['member'] ?? null;
                $candidateMember = $face['candidate_member'] ?? null;

                if (($face['registration'] ?? null) === 'REGISTERED' && is_array($matchedMember)) {
                    if ($qualityScore > $bestRegisteredQuality) {
                        $bestRegisteredFrame = [
                            'analysis' => $analysis,
                            'image' => $image,
                            'frame_number' => $frameNumber,
                        ];
                        $bestRegisteredQuality = $qualityScore;
                    }
                } elseif (in_array($reasonCode, ['IDENTITY_NOT_FOUND', 'AMBIGUOUS_FACE_MATCH'], true)) {
                    $hasClearIdentityConflict = true;
                }

                if ($allowBlurConsensus
                    && $reasonCode === 'IMAGE_TOO_BLURRY'
                    && is_array($candidateMember)
                    && is_string($candidateMember['member_code'] ?? null)
                    && $candidateMember['member_code'] !== '') {
                    $memberCode = $candidateMember['member_code'];
                    $fingerprint = hash('sha256', $image);
                    if (! isset($blurCandidateFingerprints[$fingerprint])) {
                        $blurCandidateFingerprints[$fingerprint] = $memberCode;
                        $blurCandidateVotes[$memberCode] = ($blurCandidateVotes[$memberCode] ?? 0) + 1;
                        $blurCandidateFrames[$memberCode][] = [
                            'analysis' => $analysis,
                            'image' => $image,
                            'frame_number' => $frameNumber,
                            'quality_score' => $qualityScore,
                            'member' => $candidateMember,
                        ];
                    }
                }
            }

            if ($rank[0] > $bestRank[0]
                || ($rank[0] === $bestRank[0] && $rank[1] > $bestRank[1])
                || ($rank[0] === $bestRank[0]
                    && $rank[1] === $bestRank[1]
                    && $rank[2] > ($bestRank[2] ?? -1.0))) {
                $best = [
                    'analysis' => $analysis,
                    'image' => $image,
                    'frame_diagnostics' => $frameDiagnostics,
                ];
                $bestRank = $rank;
                $bestFrameNumber = $frameNumber;
            }
        }

        if ($best === null) {
            if ($candidateError !== null) {
                throw $candidateError;
            }

            throw new FaceRecognitionApiException(
                'Tidak ada frame kamera yang dapat dianalisis.',
                422,
                'EMPTY_IMAGE',
            );
        }

        if ($bestRegisteredFrame !== null) {
            $best = $bestRegisteredFrame;
            $bestFrameNumber = $bestRegisteredFrame['frame_number'];
        } elseif ($allowBlurConsensus && ! $hasClearIdentityConflict && $blurCandidateVotes !== []) {
            arsort($blurCandidateVotes);
            $memberCodes = array_keys($blurCandidateVotes);
            $winningCode = $memberCodes[0];
            $winningVotes = $blurCandidateVotes[$winningCode];
            $runnerUpVotes = $blurCandidateVotes[$memberCodes[1] ?? ''] ?? 0;

            if ($winningVotes >= self::BLUR_CONSENSUS_MIN_FRAMES
                && $winningVotes - $runnerUpVotes >= self::BLUR_CONSENSUS_MIN_MARGIN) {
                $candidateFrames = $blurCandidateFrames[$winningCode];
                usort($candidateFrames, static function (array $left, array $right): int {
                    return $right['quality_score'] <=> $left['quality_score'];
                });
                $consensusFrame = $candidateFrames[0];
                $consensusFrame['analysis']['faces'][0]['registration'] = 'REGISTERED';
                $consensusFrame['analysis']['faces'][0]['reason_code'] = null;
                $consensusFrame['analysis']['faces'][0]['member'] = $consensusFrame['member'];
                $best = $consensusFrame;
                $bestFrameNumber = $consensusFrame['frame_number'];
                $consensusFrameCount = $winningVotes;
            }
        }

        foreach ($frameDiagnostics as &$diagnostic) {
            $diagnostic['selected'] = $diagnostic['frame'] === $bestFrameNumber;
            if ($diagnostic['selected'] && $consensusFrameCount !== null) {
                $diagnostic['consensus_frames'] = $consensusFrameCount;
            }
        }
        unset($diagnostic);
        unset($best['frame_number']);
        $best['frame_diagnostics'] = $frameDiagnostics;

        return $best;
    }

    public function getBranches(): array
    {
        return $this->request('GET', '/branches')['items'] ?? [];
    }

    public function getDevices(): array
    {
        return $this->request('GET', '/devices')['items'] ?? [];
    }

    public function createDevice(array $payload): array
    {
        if (empty($payload['branch_id'])) {
            $payload['branch_id'] = $this->branchId();
        }

        return $this->request('POST', '/devices', $payload);
    }

    public function updateDevice(string $deviceId, array $payload): array
    {
        return $this->request('PATCH', "/devices/{$deviceId}", $payload);
    }

    public function rotateDeviceCredential(string $deviceId): array
    {
        return $this->request('POST', "/devices/{$deviceId}/rotate-credential");
    }

    public function branchId(): string
    {
        $user = $this->request('GET', '/auth/me');
        if (filled($user['branch_id'] ?? null)) {
            return $user['branch_id'];
        }

        $branches = $this->request('GET', '/branches')['items'] ?? [];
        foreach ($branches as $branch) {
            if (($branch['code'] ?? null) === config('services.bisagym_face.branch_code')) {
                return $branch['id'];
            }
        }

        throw new FaceRecognitionApiException(
            'Cabang API biometrik tidak ditemukan. Periksa BISAGYM_FACE_API_BRANCH_CODE.',
            503,
            'BRANCH_NOT_CONFIGURED',
        );
    }

    private function request(
        string $method,
        string $path,
        array|string|null $body = null,
        ?string $contentType = null,
        array $attachments = [],
    ): array
    {
        $cacheKey = 'bisagym-face-api-token-'.sha1((string) config('services.bisagym_face.email'));
        $encryptedToken = Cache::get($cacheKey);
        $token = null;
        if (is_string($encryptedToken)) {
            try {
                $token = Crypt::decryptString($encryptedToken);
            } catch (DecryptException) {
                Log::warning('Discarded unreadable biometric API token cache.');
                Cache::forget($cacheKey);
            }
        }

        if (! is_string($token) || $token === '') {
            $token = $this->login($cacheKey);
        }

        $response = $this->send($method, $path, $token, $body, $contentType, $attachments);
        if ($response->status() === 401) {
            Cache::forget($cacheKey);
            $response = $this->send(
                $method,
                $path,
                $this->login($cacheKey),
                $body,
                $contentType,
                $attachments,
            );
        }

        if (! $response->successful()) {
            $payload = $response->json();
            $message = data_get($payload, 'error.message')
                ?? data_get($payload, 'detail')
                ?? 'API biometrik menolak permintaan.';

            throw new FaceRecognitionApiException(
                $message,
                min(max($response->status(), 400), 599),
                data_get($payload, 'error.code'),
            );
        }

        return $response->json() ?? [];
    }

    private function login(string $cacheKey): string
    {
        if (! $this->isConfigured()) {
            throw new FaceRecognitionApiException(
                'Kredensial API biometrik belum diatur. Isi BISAGYM_FACE_API_EMAIL dan BISAGYM_FACE_API_PASSWORD di .env.',
            );
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(3)
                ->timeout(10)
                ->post($this->baseUrl().'/api/v1/auth/login', [
                    'email' => config('services.bisagym_face.email'),
                    'password' => config('services.bisagym_face.password'),
                ]);
        } catch (ConnectionException $exception) {
            throw new FaceRecognitionApiException(
                'API biometrik tidak dapat dihubungi. Pastikan service biometrik (bisagym-api) berjalan.',
                503,
                'BIOMETRIC_API_UNAVAILABLE',
                $exception,
            );
        }

        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            $message = data_get($response->json(), 'error.message')
                ?? data_get($response->json(), 'detail')
                ?? 'Login service account ke API biometrik gagal.';

            throw new FaceRecognitionApiException($message, 503, 'BIOMETRIC_API_AUTH_FAILED');
        }

        $token = $response->json('access_token');
        $expiresIn = (int) $response->json('expires_in', 600);
        Cache::put($cacheKey, Crypt::encryptString($token), now()->addSeconds(max(60, $expiresIn - 60)));

        return $token;
    }

    private function send(
        string $method,
        string $path,
        string $token,
        array|string|null $body,
        ?string $contentType,
        array $attachments = [],
    ): Response {
        $request = Http::acceptJson()
            ->withToken($token)
            ->connectTimeout(3)
            ->timeout(20);

        foreach ($attachments as $index => $attachment) {
            $request = $request->attach(
                'frames[]',
                $attachment['contents'],
                $attachment['filename'] ?? 'enrollment-'.($index + 1).'.jpg',
                ['Content-Type' => 'image/jpeg'],
            );
        }

        if (is_string($body)) {
            $request = $request->withBody($body, $contentType ?? 'application/octet-stream');
        } elseif ($contentType !== null) {
            $request = $request->withBody((string) $body, $contentType);
        }

        try {
            $url = $this->baseUrl().'/api/v1'.$path;

            return $attachments !== []
                ? $request->send($method, $url, ['multipart' => []])
                : ($body === null
                ? $request->send($method, $url)
                : (is_array($body)
                    ? $request->send($method, $url, ['json' => $body])
                    : $request->send($method, $url)));
        } catch (ConnectionException $exception) {
            throw new FaceRecognitionApiException(
                'API biometrik tidak dapat dihubungi. Pastikan service biometrik (bisagym-api) berjalan.',
                503,
                'BIOMETRIC_API_UNAVAILABLE',
                $exception,
            );
        }
    }
}
