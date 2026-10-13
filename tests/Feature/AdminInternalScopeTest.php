<?php

namespace Tests\Feature;

use App\Models\Evaluation;
use App\Models\EvaluationPeriod;
use App\Models\Guru;
use App\Models\MataPelajaran;
use App\Models\Penilai;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Isolasi data antar sekolah untuk role admin_internal.
 *
 * Aturan yang diuji:
 * - daftar guru/asesor/evaluasi hanya milik sekolahnya sendiri
 * - school_id dari request tidak pernah dipercaya
 * - akun admin (pusat/internal) tidak boleh disentuh
 */
class AdminInternalScopeTest extends TestCase
{
    use RefreshDatabase;

    private School $sekolahA;

    private School $sekolahB;

    private User $adminInternal;

    private function seedData(): void
    {
        $this->sekolahA = School::create(['nama' => 'SMA Negeri A', 'status' => 'aktif']);
        $this->sekolahB = School::create(['nama' => 'SMA Negeri B', 'status' => 'aktif']);

        $this->adminInternal = User::create([
            'name' => 'Admin Internal A',
            'email' => 'adminint-a@test.local',
            'password' => 'rahasia12345',
            'role' => 'admin_internal',
            'school_id' => $this->sekolahA->id,
        ]);
    }

    private function guru(School $school, string $nama): Guru
    {
        $user = User::create([
            'name' => $nama,
            'email' => str($nama)->slug().'@test.local',
            'password' => 'rahasia12345',
            'role' => 'guru',
            'school_id' => $school->id,
        ]);

        return Guru::create([
            'user_id' => $user->id,
            'school_id' => $school->id,
            'nama' => $nama,
            'nip' => 'NIP'.$user->id,
            'jenis_kelamin' => 'L',
        ]);
    }

    public function test_admin_internal_hanya_melihat_guru_sekolahnya(): void
    {
        $this->seedData();
        $guruA = $this->guru($this->sekolahA, 'Zeta Ananda');
        $guruB = $this->guru($this->sekolahB, 'Yuni Brahmana');

        $response = $this->actingAs($this->adminInternal)->get(route('gurus.index'));

        $response->assertOk();
        $response->assertSee($guruA->nama);
        $response->assertDontSee($guruB->nama);
    }

    public function test_admin_internal_tidak_bisa_membuka_edit_guru_sekolah_lain(): void
    {
        $this->seedData();
        $guruB = $this->guru($this->sekolahB, 'Yuni Brahmana');

        $this->actingAs($this->adminInternal)
            ->get(route('gurus.edit', $guruB))
            ->assertForbidden();
    }

    public function test_admin_internal_tidak_bisa_menghapus_guru_sekolah_lain(): void
    {
        $this->seedData();
        $guruB = $this->guru($this->sekolahB, 'Yuni Brahmana');

        $this->actingAs($this->adminInternal)
            ->delete(route('gurus.destroy', $guruB))
            ->assertForbidden();

        $this->assertDatabaseHas('gurus', ['id' => $guruB->id]);
    }

    public function test_school_id_dari_request_diabaikan_saat_menambah_guru(): void
    {
        $this->seedData();
        $mataPelajaran = MataPelajaran::create([
            'kelompok_mapel_id' => null,
            'nama' => 'Matematika',
        ]);

        $payload = [
            'school_id' => $this->sekolahB->id, // mencoba menulis ke sekolah lain
            'nama' => 'Guru Baru',
            'nip' => 'NIP-BARU-1',
            'nuptk' => null,
            'mata_pelajaran_id' => $mataPelajaran->id,
            'kompetensi_keahlian_id' => null,
            'pangkat_golongan_id' => null,
            'jabatan_fungsional_id' => null,
            'jenis_kelamin' => 'L',
            'no_telepon' => null,
            'email' => 'guru-baru@test.local',
        ];

        $this->actingAs($this->adminInternal)
            ->post(route('gurus.store'), $payload)
            ->assertRedirect(route('gurus.index'));

        // school_id harus dipaksa ke sekolah admin internal, bukan sekolah dari request.
        $this->assertDatabaseHas('gurus', [
            'nama' => 'Guru Baru',
            'school_id' => $this->sekolahA->id,
        ]);
    }

    public function test_admin_internal_tidak_bisa_reset_password_akun_admin(): void
    {
        $this->seedData();
        $adminPusat = User::create([
            'name' => 'Admin Pusat',
            'email' => 'pusat@test.local',
            'password' => 'rahasia12345',
            'role' => 'admin',
        ]);

        $this->actingAs($this->adminInternal)
            ->post(route('users.reset-password', $adminPusat), [
                'password' => 'passwordbaru123',
                'password_confirmation' => 'passwordbaru123',
            ])
            ->assertRedirect();

        $this->assertTrue(
            Hash::check('rahasia12345', $adminPusat->fresh()->password),
            'Password Admin Pusat tidak boleh berubah oleh Admin Internal Sekolah.'
        );
    }

    public function test_admin_internal_tidak_bisa_reset_password_akun_sekolah_lain(): void
    {
        $this->seedData();
        $guruB = $this->guru($this->sekolahB, 'Yuni Brahmana');

        $this->actingAs($this->adminInternal)
            ->post(route('users.reset-password', $guruB->user), [
                'password' => 'passwordbaru123',
                'password_confirmation' => 'passwordbaru123',
            ])
            ->assertRedirect();

        $this->assertTrue(
            Hash::check('rahasia12345', $guruB->user->fresh()->password),
            'Password akun sekolah lain tidak boleh berubah.'
        );
    }

    public function test_admin_internal_bisa_reset_password_guru_sekolahnya(): void
    {
        $this->seedData();
        $guruA = $this->guru($this->sekolahA, 'Zeta Ananda');

        $this->actingAs($this->adminInternal)
            ->post(route('users.reset-password', $guruA->user), [
                'password' => 'passwordbaru123',
                'password_confirmation' => 'passwordbaru123',
            ])
            ->assertRedirect();

        $this->assertTrue(
            Hash::check('passwordbaru123', $guruA->user->fresh()->password)
        );
    }

    public function test_admin_internal_tidak_bisa_menugaskan_guru_sekolah_lain_ke_asesor(): void
    {
        $this->seedData();
        $guruB = $this->guru($this->sekolahB, 'Yuni Brahmana');

        $payload = [
            'school_id' => $this->sekolahA->id,
            'pangkat_golongan_id' => null,
            'nama' => 'Asesor Baru',
            'nip' => 'NIP-ASESOR-1',
            'jabatan' => 'Asesor Kompetensi',
            'instansi' => $this->sekolahA->nama,
            'no_telepon' => null,
            'email' => 'asesor-baru@test.local',
            'guru_ids' => [$guruB->id], // guru milik sekolah lain
        ];

        $this->actingAs($this->adminInternal)
            ->post(route('penilais.store'), $payload)
            ->assertSessionHasErrors('guru_ids.0');

        $this->assertDatabaseCount('penilais', 0);
    }

    public function test_admin_internal_tidak_bisa_membuka_edit_asesor_sekolah_lain(): void
    {
        $this->seedData();
        $userB = User::create([
            'name' => 'Asesor B',
            'email' => 'asesor-b@test.local',
            'password' => 'rahasia12345',
            'role' => 'penilai',
            'school_id' => $this->sekolahB->id,
        ]);
        $penilaiB = Penilai::create([
            'user_id' => $userB->id,
            'school_id' => $this->sekolahB->id,
            'nama' => 'Asesor B',
            'jabatan' => 'Asesor Kompetensi',
            'instansi' => $this->sekolahB->nama,
        ]);

        $this->actingAs($this->adminInternal)
            ->get(route('penilais.edit', $penilaiB))
            ->assertForbidden();
    }

    public function test_admin_internal_tidak_bisa_membuat_akun_admin_internal(): void
    {
        $this->seedData();

        $this->actingAs($this->adminInternal)
            ->post(route('users.store'), [
                'name' => 'Admin Internal Ngawur',
                'email' => 'ngawur@test.local',
                'school_id' => $this->sekolahB->id,
                'password' => 'passwordbaru123',
                'password_confirmation' => 'passwordbaru123',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'ngawur@test.local']);
    }

    public function test_admin_internal_melihat_hanya_akun_sekolahnya(): void
    {
        $this->seedData();
        $this->guru($this->sekolahA, 'Zeta Ananda');
        $this->guru($this->sekolahB, 'Yuni Brahmana');

        $response = $this->actingAs($this->adminInternal)->get(route('users.index'));

        $response->assertOk();
        $response->assertSee('Zeta Ananda');
        $response->assertDontSee('Yuni Brahmana');
    }

    public function test_admin_pusat_tetap_bisa_membuat_akun_admin_internal(): void
    {
        $this->seedData();
        $adminPusat = User::create([
            'name' => 'Admin Pusat',
            'email' => 'pusat@test.local',
            'password' => 'rahasia12345',
            'role' => 'admin',
        ]);

        $this->actingAs($adminPusat)
            ->post(route('users.store'), [
                'name' => 'Admin Internal A',
                'email' => 'adminint-a2@test.local',
                'school_id' => $this->sekolahA->id,
                'password' => 'passwordbaru123',
                'password_confirmation' => 'passwordbaru123',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('users', [
            'email' => 'adminint-a2@test.local',
            'role' => 'admin_internal',
            'school_id' => $this->sekolahA->id,
        ]);
    }

    /**
     * Admin internal boleh membuat periode evaluasi, otomatis untuk sekolahnya.
     */
    public function test_admin_internal_bisa_membuat_periode_untuk_sekolahnya(): void
    {
        $this->seedData();

        $this->actingAs($this->adminInternal)
            ->post(route('evaluation-periods.store'), [
                'nama' => 'Evaluasi Semester Ganjil',
                'tahun_ajaran' => '2025/2026',
                'semester' => 'ganjil',
                'tanggal_mulai' => '2026-07-01',
                'tanggal_selesai' => '2026-12-31',
                'status' => 'aktif',
            ])
            ->assertRedirect(route('evaluation-periods.index'));

        $this->assertDatabaseHas('evaluation_periods', [
            'nama' => 'Evaluasi Semester Ganjil',
            'school_id' => $this->sekolahA->id,
        ]);
    }

    /**
     * school_id di request tetap tidak dipercaya admin internal.
     */
    public function test_admin_internal_tidak_bisa_membuat_periode_untuk_sekolah_lain(): void
    {
        $this->seedData();

        $this->actingAs($this->adminInternal)
            ->post(route('evaluation-periods.store'), [
                'school_id' => $this->sekolahB->id,
                'nama' => 'Periode Ngawur',
                'tahun_ajaran' => '2025/2026',
                'semester' => 'ganjil',
                'tanggal_mulai' => '2026-07-01',
                'tanggal_selesai' => '2026-12-31',
                'status' => 'aktif',
            ])
            ->assertRedirect(route('evaluation-periods.index'));

        $this->assertDatabaseHas('evaluation_periods', [
            'nama' => 'Periode Ngawur',
            'school_id' => $this->sekolahA->id,
        ]);
        $this->assertDatabaseMissing('evaluation_periods', [
            'nama' => 'Periode Ngawur',
            'school_id' => $this->sekolahB->id,
        ]);
    }

    public function test_admin_internal_tidak_bisa_mengelola_periode_sekolah_lain(): void
    {
        $this->seedData();
        $periodeB = $this->periode($this->sekolahB, 'Periode Sekolah B');

        $this->actingAs($this->adminInternal)
            ->get(route('evaluation-periods.edit', $periodeB))
            ->assertForbidden();

        $this->actingAs($this->adminInternal)
            ->delete(route('evaluation-periods.destroy', $periodeB))
            ->assertForbidden();

        $this->assertDatabaseHas('evaluation_periods', ['id' => $periodeB->id]);
    }

    public function test_admin_internal_hanya_melihat_periode_sekolahnya(): void
    {
        $this->seedData();
        $this->periode($this->sekolahA, 'Periode Sekolah A');
        $this->periode($this->sekolahB, 'Periode Sekolah B');

        $response = $this->actingAs($this->adminInternal)->get(route('evaluation-periods.index'));

        $response->assertOk();
        $response->assertSee('Periode Sekolah A');
        $response->assertDontSee('Periode Sekolah B');
    }

    /**
     * Filter periode, guru, dan asesor pada Data Evaluasi harus hanya
     * menawarkan data sekolah sendiri.
     */
    public function test_filter_data_evaluasi_hanya_menampilkan_data_sekolahnya(): void
    {
        $this->seedData();
        $guruA = $this->guru($this->sekolahA, 'Zeta Ananda');
        $guruB = $this->guru($this->sekolahB, 'Yuni Brahmana');
        $this->penilai($this->sekolahA, 'Asesor Internal A');
        $this->penilai($this->sekolahB, 'Asesor Internal B');
        $periodeA = $this->periode($this->sekolahA, 'Periode Sekolah A');
        $periodeB = $this->periode($this->sekolahB, 'Periode Sekolah B');

        $response = $this->actingAs($this->adminInternal)->get(route('evaluations.index'));

        $response->assertOk();
        $response->assertSee($periodeA->nama);
        $response->assertDontSee($periodeB->nama);
        $response->assertSee($guruA->nama);
        $response->assertDontSee($guruB->nama);
        $response->assertSee('Asesor Internal A');
        $response->assertDontSee('Asesor Internal B');

        // Filter lewat query string tidak bisa menembus batas sekolah.
        $responseLain = $this->actingAs($this->adminInternal)
            ->get(route('evaluations.index', ['guru_id' => $guruB->id]));
        $responseLain->assertOk();
    }

    /**
     * Regresi: seluruh halaman form yang memakai query sekolah harus bisa
     * dibuka oleh admin internal tanpa SQL error.
     */
    public function test_admin_internal_dapat_membuka_semua_halaman_form(): void
    {
        $this->seedData();
        $guruA = $this->guru($this->sekolahA, 'Zeta Ananda');
        $penilaiA = $this->penilai($this->sekolahA, 'Asesor Internal');

        $urls = [
            route('gurus.create'),
            route('gurus.edit', $guruA),
            route('gurus.createFromPenilai', ['penilai_id' => $penilaiA->id]),
            route('penilais.create'),
            route('penilais.edit', $penilaiA),
            route('penilais.createFromGuru', ['guru_id' => $guruA->id]),
            route('users.index'),
            route('gurus.index'),
            route('penilais.index'),
            route('evaluations.index'),
            route('evaluation-periods.index'),
            route('evaluation-periods.create'),
        ];

        foreach ($urls as $url) {
            $this->actingAs($this->adminInternal)
                ->get($url)
                ->assertOk();
        }
    }

    /**
     * Halaman form admin internal hanya boleh menawarkan sekolahnya sendiri.
     */
    public function test_form_tidak_menawarkan_sekolah_lain(): void
    {
        $this->seedData();

        $response = $this->actingAs($this->adminInternal)->get(route('penilais.create'));
        $response->assertOk();
        $response->assertSee($this->sekolahA->nama);
        $response->assertDontSee($this->sekolahB->nama);

        $responseGuru = $this->actingAs($this->adminInternal)->get(route('gurus.create'));
        $responseGuru->assertOk();
        $responseGuru->assertSee($this->sekolahA->nama);
        $responseGuru->assertDontSee($this->sekolahB->nama);
    }

    /**
     * Admin internal boleh membuat penugasan evaluasi di menu Data Evaluasi.
     */
    public function test_admin_internal_bisa_membuat_penugasan_untuk_sekolahnya(): void
    {
        $this->seedData();
        $guruA = $this->guru($this->sekolahA, 'Zeta Ananda');
        $penilaiA = $this->penilai($this->sekolahA, 'Asesor Internal A');
        $periodeA = $this->periode($this->sekolahA, 'Periode Sekolah A');

        $this->actingAs($this->adminInternal)
            ->post(route('evaluations.store'), [
                'evaluation_period_id' => $periodeA->id,
                'guru_id' => $guruA->id,
                'penilai_id' => $penilaiA->id,
            ])
            ->assertRedirect(route('evaluations.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('evaluations', [
            'evaluation_period_id' => $periodeA->id,
            'guru_id' => $guruA->id,
            'penilai_id' => $penilaiA->id,
            'status' => 'draft',
        ]);
    }

    /**
     * Form buat penugasan hanya boleh menawarkan data sekolah sendiri.
     */
    public function test_form_penugasan_hanya_menampilkan_data_sekolahnya(): void
    {
        $this->seedData();
        $guruA = $this->guru($this->sekolahA, 'Zeta Ananda');
        $guruB = $this->guru($this->sekolahB, 'Yuni Brahmana');
        $this->penilai($this->sekolahA, 'Asesor Internal A');
        $this->penilai($this->sekolahB, 'Asesor Internal B');
        $this->periode($this->sekolahA, 'Periode Sekolah A');
        $this->periode($this->sekolahB, 'Periode Sekolah B');

        $response = $this->actingAs($this->adminInternal)->get(route('evaluations.create'));

        $response->assertOk();
        $response->assertSee($guruA->nama);
        $response->assertDontSee($guruB->nama);
        $response->assertSee('Asesor Internal A');
        $response->assertDontSee('Asesor Internal B');
        $response->assertSee('Periode Sekolah A');
        $response->assertDontSee('Periode Sekolah B');
    }

    /**
     * Penugasan lintas sekolah harus ditolak,apa pun id yang dikirim.
     */
    public function test_admin_internal_tidak_bisa_menugaskan_data_sekolah_lain(): void
    {
        $this->seedData();
        $guruA = $this->guru($this->sekolahA, 'Zeta Ananda');
        $guruB = $this->guru($this->sekolahB, 'Yuni Brahmana');
        $this->penilai($this->sekolahA, 'Asesor Internal A');
        $penilaiB = $this->penilai($this->sekolahB, 'Asesor Internal B');
        $periodeA = $this->periode($this->sekolahA, 'Periode Sekolah A');
        $periodeB = $this->periode($this->sekolahB, 'Periode Sekolah B');

        $kombinasi = [
            // guru sekolah lain
            ['evaluation_period_id' => $periodeA->id, 'guru_id' => $guruB->id, 'penilai_id' => $penilaiB->id],
            // asesor sekolah lain
            ['evaluation_period_id' => $periodeA->id, 'guru_id' => $guruA->id, 'penilai_id' => $penilaiB->id],
            // periode sekolah lain
            ['evaluation_period_id' => $periodeB->id, 'guru_id' => $guruA->id, 'penilai_id' => $penilaiB->id],
        ];

        foreach ($kombinasi as $payload) {
            $this->actingAs($this->adminInternal)
                ->post(route('evaluations.store'), $payload)
                ->assertForbidden();
        }

        $this->assertDatabaseCount('evaluations', 0);
    }

    /**
     * Mode ALL untuk admin internal hanya boleh membuat penugasan di sekolahnya.
     */
    public function test_admin_internal_tidak_bisa_menugaskan_sekolah_lain_lewat_mode_all(): void
    {
        $this->seedData();
        $guruB = $this->guru($this->sekolahB, 'Yuni Brahmana');
        $penilaiB = $this->penilai($this->sekolahB, 'Asesor Internal B');
        $periodeA = $this->periode($this->sekolahA, 'Periode Sekolah A');

        $this->actingAs($this->adminInternal)
            ->post(route('evaluations.store'), [
                'evaluation_period_id' => $periodeA->id,
                'penilai_id' => $penilaiB->id,
                'assign_all' => 1,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('evaluations', ['guru_id' => $guruB->id]);
    }

    /**
     * Admin internal boleh membuat penugasan untuk guru sekolahnya sendiri.
     */
    public function test_admin_internal_tidak_bisa_edit_atau_hapus_penugasan(): void
    {
        $this->seedData();
        $guruA = $this->guru($this->sekolahA, 'Zeta Ananda');
        $penilaiA = $this->penilai($this->sekolahA, 'Asesor Internal A');
        $periodeA = $this->periode($this->sekolahA, 'Periode Sekolah A');

        $evaluation = Evaluation::create([
            'evaluation_period_id' => $periodeA->id,
            'guru_id' => $guruA->id,
            'penilai_id' => $penilaiA->id,
            'status' => 'draft',
        ]);

        $this->actingAs($this->adminInternal)
            ->get(route('evaluations.edit', $evaluation))
            ->assertForbidden();

        $this->actingAs($this->adminInternal)
            ->delete(route('evaluations.destroy', $evaluation))
            ->assertForbidden();

        $this->assertDatabaseHas('evaluations', ['id' => $evaluation->id]);
    }

    /**
     * Admin internal boleh melihat detail & laporan penugasan sekolahnya (read-only).
     */
    public function test_admin_internal_bisa_melihat_detail_penugasan_sekolahnya(): void
    {
        $this->seedData();
        $evaluation = $this->evaluation($this->sekolahA);

        $this->actingAs($this->adminInternal)
            ->get(route('evaluations.show', $evaluation))
            ->assertOk();

        $this->actingAs($this->adminInternal)
            ->get(route('evaluations.report', $evaluation))
            ->assertOk();
    }

    /**
     * Penugasan sekolah lain tetap tidak boleh dibuka admin internal.
     */
    public function test_admin_internal_tidak_bisa_melihat_detail_penugasan_sekolah_lain(): void
    {
        $this->seedData();
        $evaluation = $this->evaluation($this->sekolahB);

        $this->actingAs($this->adminInternal)
            ->get(route('evaluations.show', $evaluation))
            ->assertForbidden();
    }

    /**
     * Dropdown cari pengguna pada Manajemen Akun harus offering akun sekolahnya,
     * jika tidak Select2 selalu menampilkan "Not found".
     */
    public function test_dropdown_cari_pengguna_menampilkan_akun_sekolahnya(): void
    {
        $this->seedData();
        $guruA = $this->guru($this->sekolahA, 'Zeta Ananda');
        $guruB = $this->guru($this->sekolahB, 'Yuni Brahmana');

        $response = $this->actingAs($this->adminInternal)->get(route('users.index'));

        $response->assertOk();
        $response->assertSee($guruA->user->email);
        $response->assertDontSee($guruB->user->email);
    }

    private function evaluation(School $school): Evaluation
    {
        $guru = $this->guru($school, 'Guru '.$school->nama);
        $penilai = $this->penilai($school, 'Asesor '.$school->nama);
        $periode = $this->periode($school, 'Periode '.$school->nama);

        return Evaluation::create([
            'evaluation_period_id' => $periode->id,
            'guru_id' => $guru->id,
            'penilai_id' => $penilai->id,
            'status' => 'draft',
        ]);
    }

    private function penilai(School $school, string $nama): Penilai
    {
        $user = User::create([
            'name' => $nama,
            'email' => str($nama)->slug().'@test.local',
            'password' => 'rahasia12345',
            'role' => 'penilai',
            'school_id' => $school->id,
        ]);

        return Penilai::create([
            'user_id' => $user->id,
            'school_id' => $school->id,
            'nama' => $nama,
            'jabatan' => 'Asesor Kompetensi',
            'instansi' => $school->nama,
        ]);
    }

    private function periode(School $school, string $nama): EvaluationPeriod
    {
        return EvaluationPeriod::create([
            'school_id' => $school->id,
            'nama' => $nama,
            'tahun_ajaran' => '2025/2026',
            'semester' => 'ganjil',
            'tanggal_mulai' => '2026-07-01',
            'tanggal_selesai' => '2026-12-31',
            'status' => 'aktif',
        ]);
    }
}
