<?php

namespace Tests\Unit;

use App\Http\Controllers\AttendanceController;
use App\Services\FaceRecognitionApi;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class AttendanceFaceCheckinMessageTest extends TestCase
{
    public function test_blurry_face_response_warns_against_using_a_phone_screen_photo(): void
    {
        $faceApi = Mockery::mock(FaceRecognitionApi::class);
        $faceApi->shouldReceive('analyzeBestLiveCameraFrame')
            ->once()
            ->with([str_repeat('x', 60)], true)
            ->andReturn([
                'analysis' => [
                    'faces' => [[
                        'registration' => 'UNREGISTERED',
                        'reason_code' => 'IMAGE_TOO_BLURRY',
                    ]],
                ],
                'frame_diagnostics' => [],
            ]);

        $request = Request::create('/attendance/face-checkin', 'POST', [
            'image' => base64_encode(str_repeat('x', 60)),
        ]);

        $response = app(AttendanceController::class)->faceCheckin($request, $faceApi);
        $payload = $response->getData(true);

        $this->assertSame('IMAGE_TOO_BLURRY', $payload['code']);
        $this->assertSame('Wajah Tidak Dapat Diverifikasi', $payload['title']);
        $this->assertStringContainsString('bukan foto atau video di layar HP', $payload['message']);
    }
}
