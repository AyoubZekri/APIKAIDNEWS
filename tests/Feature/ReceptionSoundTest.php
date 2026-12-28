<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Push;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReceptionSoundTest extends TestCase
{
    use RefreshDatabase;

    private function sentTo(User $user, string $type): array
    {
        // A fake key and a fake Google: nothing leaves
        $path = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($path, json_encode(['project_id' => 'p', 'client_email' => 'e', 'private_key' => 'k']));
        config(['services.fcm.credentials' => $path]);
        Cache::put('fcm.access_token', 'fake', 60);
        Http::fake(['*' => Http::response([])]);
        Push::send($user->id, 't', 'b', ['type' => $type]);
        unlink($path);
        $n = Http::recorded()->last()[0]['message']['android']['notification'];

        return [$n['channel_id'], $n['sound']];
    }

    public function test_the_reception_has_its_own_sound_on_a_phone_that_has_it(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $usual = ['kaid_alerts', 'kaid_alert'];
        $siren = ['kaid_reception', 'kaid_reception'];

        // An app not updated yet: the usual sound
        $this->postJson('/api/me/push-token', ['token' => 'old'])->assertOk();
        $this->assertSame($usual, $this->sentTo($user, 'visit'));

        $this->postJson('/api/me/push-token', ['token' => 'new', 'reception' => true])->assertOk();
        $this->assertSame($siren, $this->sentTo($user, 'visit'));
        $this->assertSame($siren, $this->sentTo($user, 'visit_answer'));
        $this->assertSame($usual, $this->sentTo($user, 'task'));
    }
}
