<?php

namespace Tests\Feature;

use App\Jobs\ApiUpdates\PersonApiUpdate;
use App\Livewire\Admin\UserProfile;
use App\Models\User;
use App\Services\ApiUvs\ApiUvsService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class UserProfileUvsTutorLinkTest extends TestCase
{
    private const UVS_ID = '2-0000002';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('role');
        });
        Schema::create('persons', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->string('person_id')->unique();
            foreach (['person_nr', 'institut_id', 'vorname', 'nachname', 'role', 'email_priv'] as $name) {
                $table->string($name)->nullable();
            }
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('users')->insert([
            ['id' => 1, 'role' => 'admin'],
            ['id' => 2, 'role' => 'tutor'],
            ['id' => 3, 'role' => 'tutor'],
        ]);
        Gate::define('users.profiles.view', fn () => true);
        Gate::define('users.edit', fn (User $user) => $user->role === 'admin');
        $this->actingAs(User::findOrFail(1));
        $this->app->instance(ApiUvsService::class, Mockery::mock(ApiUvsService::class));
        Bus::fake();
    }

    public function test_admin_checks_and_links_a_second_identity_and_queues_course_sync(): void
    {
        DB::table('persons')->insert(['user_id' => 2, 'person_id' => '1-0000001', 'email_priv' => 'first@example.test']);
        $this->mockTutorApi(2);

        Livewire::test(UvsTutorLinkTestProfile::class, ['userId' => 2])
            ->assertSee('Weitere UVS-Dozentenperson')
            ->set('uvsTutorPersonId', self::UVS_ID)
            ->call('previewUvsTutor')
            ->assertSee('Mara Beispiel')
            ->assertSee('alle 2 UVS-Kurszuordnungen')
            ->call('linkUvsTutor')
            ->assertHasNoErrors()
            ->assertSet('uvsTutorCandidate', null);

        $this->assertDatabaseHas('persons', ['person_id' => '1-0000001', 'user_id' => 2, 'email_priv' => 'first@example.test']);
        $this->assertDatabaseHas('persons', ['person_id' => self::UVS_ID, 'user_id' => 2, 'role' => 'tutor']);
        $personId = DB::table('persons')->where('person_id', self::UVS_ID)->value('id');
        Bus::assertDispatched(PersonApiUpdate::class, fn ($job) => $job->personPk === $personId && $job->withoutCooldown);
    }

    public function test_admin_can_link_an_imported_identity_without_overwriting_its_contact_data(): void
    {
        DB::table('persons')->insert(['id' => 41, 'person_id' => self::UVS_ID, 'email_priv' => 'second@example.test']);
        $this->mockTutorApi(2);

        Livewire::test(UvsTutorLinkTestProfile::class, ['userId' => 2])
            ->set('uvsTutorPersonId', self::UVS_ID)
            ->call('previewUvsTutor')
            ->call('linkUvsTutor')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('persons', ['id' => 41, 'user_id' => 2, 'email_priv' => 'second@example.test']);
        Bus::assertDispatched(PersonApiUpdate::class, fn ($job) => $job->personPk === 41 && $job->withoutCooldown);
    }

    public function test_confirmation_keeps_a_concurrently_linked_identity_with_its_current_owner(): void
    {
        DB::table('persons')->insert(['person_id' => self::UVS_ID]);
        $this->mockTutorApi(2);

        $profile = Livewire::test(UvsTutorLinkTestProfile::class, ['userId' => 2])
            ->set('uvsTutorPersonId', self::UVS_ID)
            ->call('previewUvsTutor');

        DB::table('persons')->where('person_id', self::UVS_ID)->update(['user_id' => 3]);
        $profile->call('linkUvsTutor')->assertHasErrors('uvsTutorPersonId');

        $this->assertDatabaseHas('persons', ['person_id' => self::UVS_ID, 'user_id' => 3]);
        Bus::assertNothingDispatched();
    }

    public function test_confirmation_requires_the_previewed_person_id(): void
    {
        $this->mockTutorApi(1);

        Livewire::test(UvsTutorLinkTestProfile::class, ['userId' => 2])
            ->set('uvsTutorPersonId', self::UVS_ID)
            ->call('previewUvsTutor')
            ->set('uvsTutorPersonId', '2-0000003')
            ->call('linkUvsTutor')
            ->assertHasErrors('uvsTutorPersonId');

        $this->assertDatabaseCount('persons', 0);
        Bus::assertNothingDispatched();
    }

    public function test_view_permission_alone_does_not_allow_linking(): void
    {
        $this->actingAs(User::findOrFail(3));

        Livewire::test(UvsTutorLinkTestProfile::class, ['userId' => 2])
            ->assertDontSee('Weitere UVS-Dozentenperson')
            ->set('uvsTutorPersonId', self::UVS_ID)
            ->call('previewUvsTutor')
            ->assertForbidden();

        $this->assertDatabaseCount('persons', 0);
        Bus::assertNothingDispatched();
    }

    private function mockTutorApi(int $times): void
    {
        $api = $this->app->make(ApiUvsService::class);
        $api->shouldReceive('getPersonStatus')->with(self::UVS_ID)->times($times)->andReturn([
            'ok' => true, 'data' => ['ok' => true, 'data' => [
                'person_id' => self::UVS_ID, 'mitarbeiter_id' => '2-000000200', 'is_tutor' => true,
            ]],
        ]);
        $api->shouldReceive('getTutorProgramDataByPersonId')->with(self::UVS_ID)->times($times)->andReturn([
            'ok' => true, 'data' => ['ok' => true, 'data' => [
                'tutor' => [
                    'person_id' => self::UVS_ID, 'person_nr' => '0000002', 'institut_id' => 2,
                    'vorname' => 'Mara', 'nachname' => 'Beispiel',
                ],
                'courses' => [['klassen_id' => 'CLASS-H'], ['klassen_id' => 'CLASS-OLD']],
            ]],
        ]);
    }
}

/** Render the profile section in isolation from the unrelated tabs and modals. */
class UvsTutorLinkTestProfile extends UserProfile
{
    public function render()
    {
        $profile = file_get_contents(resource_path('views/livewire/admin/user-profile.blade.php'));
        $section = strstr(strstr($profile, "            @can('users.edit')"), "            @if(auth()->user()->isAdmin())", true);

        return '<div>'.$section.'</div>';
    }
}
