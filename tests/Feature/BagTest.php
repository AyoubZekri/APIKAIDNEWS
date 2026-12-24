<?php

namespace Tests\Feature;

use App\Models\BagItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BagTest extends TestCase
{
    use RefreshDatabase;

    private function as(?array $bag, string $type = 'partial'): User
    {
        $role = Role::create(['name' => 'r' . uniqid(), 'type' => $type, 'permissions' => json_encode(['bag' => $bag ?? []])]);
        $user = User::factory()->create();
        $user->forceFill(['role_id' => $role->id])->save();
        Sanctum::actingAs($user->fresh());

        return $user;
    }

    public function test_the_three_kinds(): void
    {
        Storage::fake('local');
        $this->as(null, 'full');

        $doc = $this->post('/api/bag/create', ['type' => 'document', 'title' => 'القانون', 'file' => UploadedFile::fake()->create('قانون.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.file_name', 'قانون.pdf')->assertJsonMissingPath('data.file')->json('data.id');
        $this->postJson('/api/bag/create', ['type' => 'link', 'title' => 'الموقع', 'link' => 'https://example.com/a?b=1'])->assertCreated();
        $this->postJson('/api/bag/create', ['type' => 'note', 'title' => 'مذكرة', 'body' => "سطر\nسطر"])->assertCreated();
        $this->getJson('/api/bag')->assertOk()->assertJsonCount(3, 'data');
        $this->get('/api/bag/file?id=' . $doc)->assertOk();

        // A new file takes the old one's place; the title alone keeps it
        $old = BagItem::find($doc)->file;
        $this->postJson('/api/bag/update', ['id' => $doc, 'title' => 'قانون 2'])->assertOk()->assertJsonPath('data.title', 'قانون 2');
        Storage::disk('local')->assertExists($old);
        $this->post('/api/bag/update', ['id' => $doc, 'title' => 'قانون 2', 'file' => UploadedFile::fake()->create('b.pdf', 5, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('local')->assertMissing($old);
        $new = BagItem::find($doc)->file;
        $this->postJson('/api/bag/delete', ['ids' => BagItem::pluck('id')->all()])->assertOk();
        Storage::disk('local')->assertMissing($new);
        $this->assertSame(0, BagItem::count());
    }

    public function test_what_is_refused(): void
    {
        Storage::fake('local');
        $this->as(null, 'full');
        $this->postJson('/api/bag/create', ['title' => 'x'])->assertUnprocessable();
        $this->postJson('/api/bag/create', ['type' => 'link', 'title' => 'x', 'link' => 'javascript:alert(1)'])->assertUnprocessable();
        $this->postJson('/api/bag/create', ['type' => 'note', 'title' => 'x'])->assertUnprocessable();
        $this->postJson('/api/bag/create', ['type' => 'document', 'title' => 'x'])->assertUnprocessable();
        $this->post('/api/bag/create', ['type' => 'document', 'title' => 'x', 'file' => UploadedFile::fake()->create('a.php', 2, 'text/x-php')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame(0, BagItem::count());
    }

    public function test_rights(): void
    {
        $item = BagItem::create(['type' => 'note', 'title' => 'x', 'body' => 'y']);
        $this->getJson('/api/bag')->assertUnauthorized();
        $this->as([]);
        $this->getJson('/api/bag')->assertForbidden();
        $this->as(['view' => true]);
        $this->getJson('/api/bag')->assertOk();
        $this->postJson('/api/bag/create', ['type' => 'note', 'title' => 'x', 'body' => 'y'])->assertForbidden();
        $this->postJson('/api/bag/update', ['id' => $item->id, 'title' => 'x', 'body' => 'y'])->assertForbidden();
        $this->postJson('/api/bag/delete', ['ids' => [$item->id]])->assertForbidden();
    }
}
