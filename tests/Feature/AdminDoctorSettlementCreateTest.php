<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireTwoFactor;
use App\Models\Doctor;
use App\Models\DoctorSettlement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminDoctorSettlementCreateTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function admin_can_create_custom_date_range_settlement_for_doctor(): void
    {
        $doctor = $this->seedDoctor();
        $admin = User::create([
            'name' => 'Settlement Admin',
            'email' => 'admin-settlement-create-'.uniqid().'@example.com',
            'password' => Hash::make('password'),
            'role' => 'admin',
            'is_admin' => true,
            'is_active' => true,
        ]);

        $this->withoutMiddleware([RequireTwoFactor::class]);
        $this->actingAs($admin, 'admin');

        $response = $this->post(route('admin.doctor-settlements.store'), [
            'doctor_id' => $doctor->id,
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-10',
            'initial_status' => 'draft',
            'notes' => 'Admin created',
        ]);

        $response->assertRedirect();

        $settlement = DoctorSettlement::query()->where('doctor_id', $doctor->id)->first();
        $this->assertNotNull($settlement);
        $this->assertSame('custom', $settlement->period_type);
        $this->assertSame('2026-10-01', $settlement->period_start->format('Y-m-d'));
        $this->assertSame('2026-10-10', $settlement->period_end->format('Y-m-d'));
        $this->assertSame(DoctorSettlement::STATUS_DRAFT, $settlement->status);
        $this->assertSame('Admin created', $settlement->notes);
    }

    private function seedDoctor(): Doctor
    {
        $user = User::create([
            'name' => 'Dr Create Test',
            'email' => 'dr-create-'.uniqid().'@example.com',
            'password' => Hash::make('password'),
            'role' => 'doctor',
            'is_active' => true,
        ]);

        return Doctor::create([
            'user_id' => $user->id,
            'first_name' => 'Create',
            'last_name' => 'Test',
            'email' => $user->email,
            'is_active' => true,
        ]);
    }
}