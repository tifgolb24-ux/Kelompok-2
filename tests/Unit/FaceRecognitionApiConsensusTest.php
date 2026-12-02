<?php

namespace Tests\Unit;

use App\Services\FaceRecognitionApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FaceRecognitionApiConsensusTest extends TestCase
{
    public function test_blurry_frame_candidates_require_multiple_consistent_matches(): void
    {
        $this->configureApi([
            $this->blurryFrame('MEMBER-1'),
            $this->blurryFrame('MEMBER-1'),
            $this->blurryFrame('MEMBER-1'),
            $this->blurryFrame('MEMBER-2'),
            $this->blurryFrame('MEMBER-2'),
        ]);

        $result = app(FaceRecognitionApi::class)->analyzeBestLiveCameraFrame(
            ['frame-1', 'frame-2', 'frame-3', 'frame-4', 'frame-5'],
            true,
        );

        $this->assertSame('UNREGISTERED', $result['analysis']['faces'][0]['registration']);
        $this->assertSame('IMAGE_TOO_BLURRY', $result['analysis']['faces'][0]['reason_code']);
        $this->assertCount(5, $result['frame_diagnostics']);
        $this->assertArrayNotHasKey('frame_number', $result);
    }

    public function test_single_blurry_frame_candidate_does_not_register_without_consensus(): void
    {
        $this->configureApi([$this->blurryFrame('MEMBER-1')]);

        $result = app(FaceRecognitionApi::class)->analyzeBestLiveCameraFrame(['frame-1']);

        $this->assertSame('UNREGISTERED', $result['analysis']['faces'][0]['registration']);
        $this->assertSame('IMAGE_TOO_BLURRY', $result['analysis']['faces'][0]['reason_code']);
    }

    public function test_repeated_identical_blurry_frame_does_not_count_as_consensus(): void
    {
        $this->configureApi([
            $this->blurryFrame('MEMBER-1'),
            $this->blurryFrame('MEMBER-1'),
            $this->blurryFrame('MEMBER-1'),
        ]);

        $result = app(FaceRecognitionApi::class)->analyzeBestLiveCameraFrame(
            ['same-frame', 'same-frame', 'same-frame'],
            true,
        );

        $this->assertSame('UNREGISTERED', $result['analysis']['faces'][0]['registration']);
        $this->assertSame('IMAGE_TOO_BLURRY', $result['analysis']['faces'][0]['reason_code']);
    }

    public function test_clear_identity_conflict_blocks_blurry_candidate_consensus(): void
    {
        $clearConflict = $this->blurryFrame('MEMBER-1');
        $clearConflict['faces'][0]['quality_score'] = 0.95;
        $clearConflict['faces'][0]['reason_code'] = 'IDENTITY_NOT_FOUND';
        $clearConflict['faces'][0]['candidate_member'] = null;
        $this->configureApi([
            $this->blurryFrame('MEMBER-1'),
            $this->blurryFrame('MEMBER-1'),
            $this->blurryFrame('MEMBER-1'),
            $clearConflict,
        ]);

        $result = app(FaceRecognitionApi::class)->analyzeBestLiveCameraFrame(
            ['frame-1', 'frame-2', 'frame-3', 'clear-conflict'],
            true,
        );

        $this->assertSame('UNREGISTERED', $result['analysis']['faces'][0]['registration']);
        $this->assertSame('IDENTITY_NOT_FOUND', $result['analysis']['faces'][0]['reason_code']);
    }

    public function test_consistent_blurry_candidates_are_registered_after_consensus(): void
    {
        $this->configureApi([
            $this->blurryFrame('MEMBER-1'),
            $this->blurryFrame('MEMBER-1'),
            $this->blurryFrame('MEMBER-1'),
        ]);

        $result = app(FaceRecognitionApi::class)->analyzeBestLiveCameraFrame(
            ['frame-1', 'frame-2', 'frame-3'],
            true,
        );

        $this->assertSame('REGISTERED', $result['analysis']['faces'][0]['registration']);
        $this->assertNull($result['analysis']['faces'][0]['reason_code']);
        $this->assertSame('MEMBER-1', $result['analysis']['faces'][0]['member']['member_code']);
        $this->assertCount(1, array_filter(
            $result['frame_diagnostics'],
            static fn (array $diagnostic): bool => $diagnostic['selected'],
        ));
        $selectedDiagnostic = array_values(array_filter(
            $result['frame_diagnostics'],
            static fn (array $diagnostic): bool => $diagnostic['selected'],
        ))[0];
        $this->assertSame(3, $selectedDiagnostic['consensus_frames']);
    }

    public function test_frame_selection_breaks_equal_quality_ties_by_sharpness(): void
    {
        $clearer = $this->blurryFrame('MEMBER-1');
        $clearer['faces'][0]['blur_ratio'] = 0.9;
        $this->configureApi([
            $this->blurryFrame('MEMBER-1'),
            $clearer,
        ]);

        $result = app(FaceRecognitionApi::class)->analyzeBestLiveCameraFrame(
            ['first-frame', 'sharper-frame'],
        );

        $this->assertSame('sharper-frame', $result['image']);
        $this->assertSame(0.9, $result['frame_diagnostics'][1]['blur_ratio']);
    }

    public function test_enrollment_batch_is_sent_as_multipart_frames(): void
    {
        config([
            'services.bisagym_face.url' => 'https://face.test',
            'services.bisagym_face.email' => 'staff@example.test',
            'services.bisagym_face.password' => 'test-password',
        ]);
        Cache::flush();
        $isMultipart = false;
        $body = null;

        Http::fake(function ($request) use (&$isMultipart, &$body) {
            if (str_contains($request->url(), '/auth/login')) {
                return Http::response(['access_token' => 'test-token', 'expires_in' => 600]);
            }
            if (str_contains($request->url(), '/samples')) {
                $isMultipart = $request->isMultipart();
                $body = $request->body();

                return Http::response(['pose_type' => 'FRONT'], 201);
            }

            return Http::response([], 404);
        });

        $result = app(FaceRecognitionApi::class)->uploadSampleBatch(
            'session-1',
            'FRONT',
            ['jpeg-frame-one', 'jpeg-frame-two'],
        );

        $this->assertSame('FRONT', $result['pose_type']);
        $this->assertTrue($isMultipart);
        $this->assertStringContainsString('frames[]', $body);
        $this->assertStringContainsString('jpeg-frame-two', $body);
    }

    /**
     * @param list<array<string, mixed>> $responses
     */
    private function configureApi(array $responses): void
    {
        config([
            'services.bisagym_face.url' => 'https://face.test',
            'services.bisagym_face.email' => 'staff@example.test',
            'services.bisagym_face.password' => 'test-password',
        ]);
        Cache::flush();

        Http::fake(function ($request) use (&$responses) {
            if (str_contains($request->url(), '/auth/login')) {
                return Http::response(['access_token' => 'test-token', 'expires_in' => 600]);
            }
            if (str_contains($request->url(), '/auth/me')) {
                return Http::response(['branch_id' => 'branch-1']);
            }
            if (str_contains($request->url(), '/live-camera/frames')) {
                return Http::response(array_shift($responses));
            }

            return Http::response([], 404);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function blurryFrame(string $memberCode): array
    {
        return [
            'image_width' => 640,
            'image_height' => 480,
            'face_count' => 1,
            'faces' => [[
                'bounding_box' => ['x' => 60, 'y' => 70, 'width' => 160, 'height' => 210],
                'quality_score' => 0.70,
                'blur_ratio' => 0.60,
                'registration' => 'UNREGISTERED',
                'reason_code' => 'IMAGE_TOO_BLURRY',
                'member' => null,
                'candidate_member' => [
                    'full_name' => 'Test Member',
                    'member_code' => $memberCode,
                ],
            ]],
        ];
    }
}
