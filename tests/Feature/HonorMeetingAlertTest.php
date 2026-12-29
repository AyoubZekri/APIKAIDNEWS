<?php

namespace Tests\Feature;

use App\Models\Meeting;
use App\Models\Role;
use App\Models\User;
use App\Services\Alerts\AlertPusher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** «سجلّ الوفاء والتحفيز» reminds of itself at every meeting: a day before, an hour before, then during it */
class HonorMeetingAlertTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $permissions): User
    {
        $role = Role::create(['name' => 'r' . uniqid(), 'type' => 'partial', 'permissions' => json_encode($permissions)]);
        $user = User::factory()->create();
        $user->forceFill(['role_id' => $role->id])->save();

        return $user->fresh();
    }

    public function test_the_register_reminds_at_each_stage_of_a_meeting(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 10:00', 'Africa/Algiers'));
        $sees = $this->user(['honors' => ['view' => true], 'meetings' => ['view' => true]]);
        $not = $this->user(['meetings' => ['view' => true]]);
        Meeting::create(['topic' => 'خطة الشهر', 'date' => '2026-12-31', 'time' => '09:30'])->members()->sync([$not->id]);

        $at = function (string $when) use ($sees) {
            Carbon::setTestNow(Carbon::parse($when, 'Africa/Algiers'));

            return array_values(array_filter(AlertPusher::alerts($sees->fresh(), ['meetings']), fn ($a) => $a['link'] === '/honors'));
        };
        $this->assertSame([], $at('2026-12-30 09:00'));
        $this->assertSame('سجلّ الوفاء والتحفيز: اجتماع قريب', $at('2026-12-30 09:31')[0]['title']);
        $this->assertSame('سجلّ الوفاء والتحفيز: اجتماع خلال 45 دقيقة', $at('2026-12-31 08:45')[0]['title']);
        $live = $at('2026-12-31 09:35');
        $this->assertSame(['سجلّ الوفاء والتحفيز: الاجتماع جارٍ الآن', 'خطة الشهر'], [$live[0]['title'], $live[0]['heading']]);
        $this->assertSame([], $at('2026-12-31 11:31'));

        // Without the register: none
        Carbon::setTestNow(Carbon::parse('2026-12-31 08:45', 'Africa/Algiers'));
        $this->assertSame([], array_filter(AlertPusher::alerts($not, ['meetings']), fn ($a) => $a['link'] === '/honors'));
    }
}
