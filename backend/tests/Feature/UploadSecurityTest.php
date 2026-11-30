<?php

namespace Tests\Feature;

use App\Models\Diary;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Subidas seguras: políglota GIF nunca guardado con extensión peligrosa (B1).
 *
 * Un GIF válido seguido de HTML/JS se acepta hoy porque la validación mira
 * el contenido (image/gif) pero el nombre lo elige el cliente
 * (getClientOriginalExtension). Estos tests fijan el comportamiento seguro:
 * 422 o extensión de imagen elegida por el servidor; nunca .html/.js/.svg.
 */
class UploadSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** Extensiones peligrosas que el servidor nunca debe conservar. */
    private const DANGEROUS = ['html', 'js', 'svg'];

    /** Extensiones de imagen que el servidor sí puede elegir. */
    private const SAFE_IMAGE = ['jpeg', 'png', 'jpg', 'gif', 'webp'];

    private function tripFor(User $user): Trip
    {
        $trip = Trip::factory()->create();
        $trip->users()->attach($user->id, ['permission' => 'admin']);

        return $trip;
    }

    /** GIF mínimo de 1px seguido de un payload HTML: en producción el contenido se detecta como image/gif. */
    private function gifPolyglot(): string
    {
        return base64_decode('R0lGODdhAQABAIAAAP///////ywAAAAAAQABAAACAkQBADs=')
            . '<script>alert(1)</script>';
    }

    /**
     * Fichero políglota tal como llega en producción: el nombre lo elige el
     * cliente (x.html) pero el contenido es GIF, así que el servidor lo
     * detecta como image/gif. El fake de Laravel deriva el mime del nombre,
     * por eso se fija a image/gif para reproducir el caso real.
     */
    private function polyglotFile(string $ext): UploadedFile
    {
        return UploadedFile::fake()
            ->createWithContent("x.{$ext}", $this->gifPolyglot())
            ->mimeType('image/gif');
    }

    /** PNG real de 1px sin necesidad de GD. */
    private function pngFile(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==')
        );
    }

    /** JPEG real mínimo sin necesidad de GD. */
    private function jpegFile(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFAABAAAAAAAAAAAAAAAAAAAAAP/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AK//9k=')
        );
    }

    private function validDiaryPayload(): array
    {
        return [
            'description' => 'Una descripción de diario válida y larga',
            'date' => now()->format('Y-m-d'),
        ];
    }

    public function test_diary_create_polyglot_nunca_guarda_extension_peligrosa(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $trip = $this->tripFor($user);
        Passport::actingAs($user);

        foreach (self::DANGEROUS as $ext) {
            $file = $this->polyglotFile($ext);

            $response = $this->post("/api/trip/{$trip->id}/diaries", array_merge(
                $this->validDiaryPayload(),
                ['image' => $file]
            ));

            if ($response->status() === 422) {
                // Rechazo válido solo si es por el fichero y no quedó nada en disco.
                $this->assertArrayHasKey('image', $response->json('data'));
                $this->assertSame([], Storage::disk('public')->allFiles());
                continue;
            }

            $response->assertCreated();
            $path = $response->json('data.image_path');

            $this->assertNotEmpty($path, "diary create con x.{$ext} no devolvió image_path");
            $stored = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));
            $this->assertNotContains(
                $stored,
                self::DANGEROUS,
                "diary create guardó un políglota con extensión peligrosa .{$stored}"
            );
            $this->assertContains(
                $stored,
                self::SAFE_IMAGE,
                "diary create guardó extensión no imagen .{$stored}"
            );
            Storage::disk('public')->assertExists($path);
            $this->assertDatabaseHas('diaries', ['image_path' => $path]);
        }
    }

    public function test_diary_update_polyglot_nunca_guarda_extension_peligrosa(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $trip = $this->tripFor($user);
        Passport::actingAs($user);

        $diary = $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $user->id]
        ));

        foreach (self::DANGEROUS as $ext) {
            $file = $this->polyglotFile($ext);

            // Laravel no parsea multipart en PUT: el frontend usa POST con _method=PUT.
            $response = $this->post("/api/trip/{$trip->id}/diaries/{$diary->id}", [
                '_method' => 'PUT',
                'image' => $file,
            ]);

            if ($response->status() === 422) {
                // Rechazo válido solo si es por el fichero y no quedó nada en disco.
                $this->assertArrayHasKey('image', $response->json('data'));
                $this->assertSame([], Storage::disk('public')->allFiles());
                continue;
            }

            $response->assertOk();
            $path = $response->json('data.image_path');

            $this->assertNotEmpty($path, "diary update con x.{$ext} no devolvió image_path");
            $stored = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));
            $this->assertNotContains(
                $stored,
                self::DANGEROUS,
                "diary update guardó un políglota con extensión peligrosa .{$stored}"
            );
            $this->assertContains(
                $stored,
                self::SAFE_IMAGE,
                "diary update guardó extensión no imagen .{$stored}"
            );
            Storage::disk('public')->assertExists($path);
        }
    }

    public function test_avatar_polyglot_nunca_guarda_extension_peligrosa(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        Passport::actingAs($user);

        foreach (self::DANGEROUS as $ext) {
            $file = $this->polyglotFile($ext);

            $response = $this->post('/api/user/avatar', ['avatar' => $file]);

            if ($response->status() === 422) {
                // Rechazo válido solo si es por el fichero y no quedó nada en disco.
                $this->assertArrayHasKey('avatar', $response->json('data'));
                $this->assertSame([], Storage::disk('public')->allFiles());
                continue;
            }

            $response->assertOk();
            $path = $response->json('data.avatar');

            $this->assertNotEmpty($path, "avatar con x.{$ext} no devolvió avatar");
            $stored = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));
            $this->assertNotContains(
                $stored,
                self::DANGEROUS,
                "avatar guardó un políglota con extensión peligrosa .{$stored}"
            );
            $this->assertContains(
                $stored,
                self::SAFE_IMAGE,
                "avatar guardó extensión no imagen .{$stored}"
            );
            Storage::disk('public')->assertExists($path);
        }
    }

    public function test_diary_create_acepta_png_normal(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $trip = $this->tripFor($user);
        Passport::actingAs($user);

        $response = $this->post("/api/trip/{$trip->id}/diaries", array_merge(
            $this->validDiaryPayload(),
            ['image' => $this->pngFile('foto.png')]
        ));

        $response->assertCreated();
        $path = $response->json('data.image_path');
        $this->assertNotEmpty($path);
        Storage::disk('public')->assertExists($path);
        $this->assertSame('png', strtolower(pathinfo($path, PATHINFO_EXTENSION)));
    }

    public function test_diary_update_acepta_jpeg_normal(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $trip = $this->tripFor($user);
        Passport::actingAs($user);

        $diary = $trip->diaries()->create(array_merge(
            $this->validDiaryPayload(),
            ['user_id' => $user->id]
        ));

        $response = $this->post("/api/trip/{$trip->id}/diaries/{$diary->id}", [
            '_method' => 'PUT',
            'image' => $this->jpegFile('foto.jpg'),
        ]);

        $response->assertOk();
        $path = $response->json('data.image_path');
        $this->assertNotEmpty($path);
        Storage::disk('public')->assertExists($path);
        $this->assertContains(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg']);
    }

    public function test_avatar_acepta_png_normal(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        Passport::actingAs($user);

        $response = $this->post('/api/user/avatar', [
            'avatar' => $this->pngFile('avatar.png'),
        ]);

        $response->assertOk();
        $path = $response->json('data.avatar');
        $this->assertNotEmpty($path);
        Storage::disk('public')->assertExists($path);
    }
}
