<?php

namespace Tests\Feature;

use App\Models\Landlord;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

class ExistingBoardingHouseBulkRoomsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_add_multiple_rooms_with_optional_fields(): void
    {
        $landlord = $this->owner();
        $house = $landlord->boardingHouses()->create(['name' => 'BeeHouse', 'address' => 'Dĩ An']);
        $house->rooms()->create(['room_code' => '100', 'status' => 'AVAILABLE']);

        $this->actingAsOwner($landlord)->postJson("/api/boarding-houses/{$house->id}/rooms/bulk", [
            'rooms' => [
                ['room_code' => ' 101 ', 'area' => 20.5, 'monthly_rent' => 3800000, 'max_tenants' => 2],
                ['room_code' => '102', 'area' => null, 'monthly_rent' => null, 'max_tenants' => null],
            ],
        ])->assertCreated()->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Đã thêm 2 phòng thành công.')
            ->assertJsonPath('data', null);

        $this->assertDatabaseHas('rooms', ['boarding_house_id' => $house->id, 'room_code' => '101', 'area' => 20.5, 'monthly_rent' => 3800000, 'max_tenants' => 2]);
        $this->assertDatabaseHas('rooms', ['boarding_house_id' => $house->id, 'room_code' => '102', 'area' => null, 'monthly_rent' => null, 'max_tenants' => null]);
        $this->assertDatabaseCount('rooms', 3);
    }

    public function test_bulk_creation_supports_private_room_type_per_room_and_clears_it_for_dormitories(): void
    {
        $landlord = $this->owner();
        $house = $landlord->boardingHouses()->create(['name' => 'BeeHouse', 'address' => 'Dĩ An']);

        $this->actingAsOwner($landlord)->postJson("/api/boarding-houses/{$house->id}/rooms/bulk", [
            'rooms' => [
                ['room_code' => '101', 'room_type' => 'PRIVATE_ROOM', 'private_room_type' => 'STUDIO'],
                ['room_code' => '102', 'room_type' => 'PRIVATE_ROOM', 'private_room_type' => 'LOFT'],
                ['room_code' => '103', 'room_type' => 'DORMITORY', 'private_room_type' => 'STUDIO'],
            ],
        ])->assertCreated();

        $this->assertDatabaseHas('rooms', ['boarding_house_id' => $house->id, 'room_code' => '101', 'room_type' => 'PRIVATE_ROOM', 'private_room_type' => 'STUDIO']);
        $this->assertDatabaseHas('rooms', ['boarding_house_id' => $house->id, 'room_code' => '102', 'room_type' => 'PRIVATE_ROOM', 'private_room_type' => 'LOFT']);
        $this->assertDatabaseHas('rooms', ['boarding_house_id' => $house->id, 'room_code' => '103', 'room_type' => 'DORMITORY', 'private_room_type' => null]);
    }

    public function test_existing_code_rejects_entire_batch(): void
    {
        $landlord = $this->owner();
        $house = $landlord->boardingHouses()->create(['name' => 'BeeHouse', 'address' => 'Dĩ An']);
        $house->rooms()->create(['room_code' => 'P101', 'status' => 'AVAILABLE']);

        $this->actingAsOwner($landlord)->postJson("/api/boarding-houses/{$house->id}/rooms/bulk", [
            'rooms' => [['room_code' => 'P102'], ['room_code' => 'p101']],
        ])->assertUnprocessable()->assertJsonValidationErrors('rooms.1.room_code');

        $this->assertDatabaseCount('rooms', 1);
    }

    public function test_duplicate_codes_in_batch_are_rejected(): void
    {
        $landlord = $this->owner();
        $house = $landlord->boardingHouses()->create(['name' => 'BeeHouse', 'address' => 'Dĩ An']);

        $this->actingAsOwner($landlord)->postJson("/api/boarding-houses/{$house->id}/rooms/bulk", [
            'rooms' => [['room_code' => ' P101 '], ['room_code' => 'p101']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['rooms.0.room_code', 'rooms.1.room_code']);
        $this->assertDatabaseCount('rooms', 0);
    }

    public function test_foreign_house_returns_404_and_unauthenticated_returns_401(): void
    {
        $landlord = $this->owner();
        $house = $landlord->boardingHouses()->create(['name' => 'BeeHouse', 'address' => 'Dĩ An']);
        $url = "/api/boarding-houses/{$house->id}/rooms/bulk";
        $payload = ['rooms' => [['room_code' => '101']]];

        $this->postJson($url, $payload)->assertUnauthorized();
        $this->actingAsOwner($this->owner())->postJson($url, $payload)->assertNotFound();
        $manager = User::factory()->create();
        $house->managers()->attach($manager->id);
        $this->actingAs($manager, 'sanctum')->postJson($url, $payload)->assertNotFound();
        $this->assertDatabaseCount('rooms', 0);
    }

    public function test_failed_room_creation_rolls_back_all_rooms(): void
    {
        $landlord = $this->owner();
        $house = $landlord->boardingHouses()->create(['name' => 'BeeHouse', 'address' => 'Dĩ An']);
        Event::listen('eloquent.creating: '.Room::class, function (Room $room): void {
            if ($room->room_code === '102') {
                throw new RuntimeException('Simulated failure.');
            }
        });

        try {
            $this->actingAsOwner($landlord)->postJson("/api/boarding-houses/{$house->id}/rooms/bulk", [
                'rooms' => [['room_code' => '101'], ['room_code' => '102']],
            ])->assertStatus(500);
            $this->assertDatabaseCount('rooms', 0);
        } finally {
            Event::forget('eloquent.creating: '.Room::class);
        }
    }

    public function test_multi_floor_batch_reuses_existing_floor_and_preserves_order(): void
    {
        $landlord = $this->owner();
        $house = $landlord->boardingHouses()->create(['name' => 'BeeHouse', 'address' => 'Dĩ An']);
        $floor = $house->floors()->create(['name' => 'Tầng 1', 'sort_order' => 4]);
        $house->rooms()->create(['room_code' => 'P100', 'floor_id' => $floor->id, 'sort_order' => 7, 'status' => 'AVAILABLE']);
        $this->actingAsOwner($landlord)->postJson("/api/boarding-houses/{$house->id}/rooms/bulk", [
            'floors' => [['client_key' => 'a', 'name' => 'tầng 1'], ['client_key' => 'b', 'name' => 'Tầng 2']],
            'rooms' => [
                ['room_code' => 'P101', 'floor_client_key' => 'a', 'monthly_rent' => 3500000],
                ['room_code' => 'P201', 'floor_client_key' => 'b', 'monthly_rent' => null],
                ['room_code' => 'P202', 'floor_client_key' => 'b', 'room_type' => 'DORMITORY'],
            ],
        ])->assertCreated();
        $second = $house->floors()->where('name', 'Tầng 2')->firstOrFail();
        $this->assertDatabaseCount('floors', 2);
        $this->assertDatabaseHas('floors', ['id' => $floor->id, 'name' => 'Tầng 1', 'sort_order' => 4]);
        $this->assertDatabaseHas('rooms', ['room_code' => 'P101', 'floor_id' => $floor->id, 'sort_order' => 8, 'monthly_rent' => 3500000]);
        $this->assertDatabaseHas('rooms', ['room_code' => 'P201', 'floor_id' => $second->id, 'sort_order' => 1, 'monthly_rent' => null]);
        $this->assertDatabaseHas('rooms', ['room_code' => 'P202', 'floor_id' => $second->id, 'sort_order' => 2, 'room_type' => 'DORMITORY']);
    }

    public function test_multi_floor_duplicate_code_or_unknown_key_creates_nothing(): void
    {
        $landlord = $this->owner();
        $house = $landlord->boardingHouses()->create(['name' => 'BeeHouse', 'address' => 'Dĩ An']);
        $house->rooms()->create(['room_code' => 'P101', 'status' => 'AVAILABLE']);
        $url = "/api/boarding-houses/{$house->id}/rooms/bulk";
        $payload = ['floors' => [['client_key' => 'a', 'name' => 'Tầng 1']], 'rooms' => [['room_code' => 'p101', 'floor_client_key' => 'a']]];
        $this->actingAsOwner($landlord)->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('rooms.0.room_code');
        $payload['rooms'] = [['room_code' => 'P102', 'floor_client_key' => 'unknown']];
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('rooms.0.floor_client_key');
        $this->assertDatabaseCount('floors', 0);
        $this->assertDatabaseCount('rooms', 1);
    }

    public function test_multi_floor_room_failure_rolls_back_created_floors_too(): void
    {
        $landlord = $this->owner();
        $house = $landlord->boardingHouses()->create(['name' => 'BeeHouse', 'address' => 'Dĩ An']);
        Event::listen('eloquent.creating: '.Room::class, function (Room $room): void {
            if ($room->room_code === 'P201') {
                throw new RuntimeException('Simulated failure.');
            }
        });
        try {
            $this->actingAsOwner($landlord)->postJson("/api/boarding-houses/{$house->id}/rooms/bulk", [
                'floors' => [['client_key' => 'a', 'name' => 'Tầng 1'], ['client_key' => 'b', 'name' => 'Tầng 2']],
                'rooms' => [['room_code' => 'P101', 'floor_client_key' => 'a'], ['room_code' => 'P201', 'floor_client_key' => 'b']],
            ])->assertStatus(500);
            $this->assertDatabaseCount('floors', 0);
            $this->assertDatabaseCount('rooms', 0);
        } finally {
            Event::forget('eloquent.creating: '.Room::class);
        }
    }

    public function test_unused_floor_definitions_do_not_create_empty_floors(): void
    {
        $landlord = $this->owner();
        $house = $landlord->boardingHouses()->create(['name' => 'BeeHouse', 'address' => 'Dĩ An']);
        $this->actingAsOwner($landlord)->postJson("/api/boarding-houses/{$house->id}/rooms/bulk", [
            'floors' => [['client_key' => 'one', 'name' => 'Tầng 1'], ['client_key' => 'two', 'name' => 'Tầng 2']],
            'rooms' => [['room_code' => 'P101', 'floor_client_key' => 'one']],
        ])->assertCreated();
        $this->assertDatabaseCount('floors', 1);
        $this->assertDatabaseMissing('floors', ['boarding_house_id' => $house->id, 'name' => 'Tầng 2']);
    }

    private function owner(): Landlord
    {
        $user = User::factory()->create();

        return Landlord::create(['user_id' => $user->id, 'full_name' => $user->name, 'phone' => '0900000000']);
    }

    private function actingAsOwner(Landlord $landlord): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($landlord->user->createToken('test')->plainTextToken);
    }
}
