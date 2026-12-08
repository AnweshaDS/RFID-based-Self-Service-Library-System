<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\KohaPhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PatronVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function createAuthorizedUser(): User
    {
        $role = Role::create(['name' => 'Librarian']);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    public function test_unauthenticated_user_cannot_access_patron_photo(): void
    {
        $response = $this->get(route('patron-verification.photo', ['patronId' => 10021]));
        $response->assertRedirect(route('login'));
    }

    public function test_photo_endpoint_returns_jpeg_image_when_available(): void
    {
        $user = $this->createAuthorizedUser();

        $mockPhotos = $this->createMock(KohaPhotoService::class);
        $mockPhotos->expects($this->once())
            ->method('get')
            ->with(10021)
            ->willReturn('fake-jpeg-bytes');

        $this->app->instance(KohaPhotoService::class, $mockPhotos);

        $response = $this->actingAs($user)->get(route('patron-verification.photo', ['patronId' => 10021]));

        $response->assertOk();
        $this->assertEquals('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertEquals('fake-jpeg-bytes', $response->getContent());
    }

    public function test_photo_endpoint_returns_404_when_no_photo_in_koha(): void
    {
        $user = $this->createAuthorizedUser();

        $mockPhotos = $this->createMock(KohaPhotoService::class);
        $mockPhotos->expects($this->once())
            ->method('get')
            ->with(99999)
            ->willReturn(null);

        $this->app->instance(KohaPhotoService::class, $mockPhotos);

        $response = $this->actingAs($user)->get(route('patron-verification.photo', ['patronId' => 99999]));

        $response->assertNotFound();
    }
}