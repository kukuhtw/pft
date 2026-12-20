<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Livewire\Transactions;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\BuildsFinance;
use Tests\TestCase;

final class TransactionExportTest extends TestCase
{
    use BuildsFinance;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('finance.display_timezone'));
    }

    public function test_export_panel_offers_duration_presets_and_builds_the_download_link(): void
    {
        $user = $this->provisionedUser();
        $bca = $this->openAccount($user, 'BCA', 'BANK', 'BCA', 1_000_000);
        $this->expense($user, $bca, 25_000);
        $this->actingAs($user);
        $today = $this->today();

        $component = Livewire::test(Transactions::class)
            ->call('openExport')
            ->assertSet('exportPreset', 'this_month')
            ->assertSet('exportFrom', $today->startOfMonth()->toDateString())
            ->assertSet('exportTo', $today->toDateString())
            ->assertSee('Unduh CSV')
            ->assertViewHas('exportCount', 2); // opening balance + expense

        $component->set('exportPreset', 'last_year')
            ->assertSet('exportFrom', $today->subYearNoOverflow()->startOfYear()->toDateString())
            ->assertSet('exportTo', $today->subYearNoOverflow()->endOfYear()->toDateString())
            ->assertViewHas('exportCount', 0);

        $component->set('exportPreset', 'last_30_days')
            ->assertSet('exportFrom', $today->subDays(29)->toDateString())
            ->assertViewHas('exportUrl', fn (string $url) => str_contains($url, 'from='.$today->subDays(29)->toDateString()) && str_contains($url, 'to='.$today->toDateString()));

        // Editing a date switches to a custom range; an inverted range blocks the download.
        $component->set('exportFrom', '2026-03-01')->assertSet('exportPreset', 'custom')
            ->set('exportTo', '2026-02-01')
            ->assertSee('Tanggal akhir tidak boleh sebelum tanggal awal.')
            ->assertViewHas('exportUrl', null);
    }

    public function test_export_panel_starts_from_the_list_date_filter_and_carries_filters(): void
    {
        $user = $this->provisionedUser();
        $this->actingAs($user);
        $food = $this->category($user, 'FOOD');

        Livewire::test(Transactions::class)
            ->set('dateFrom', '2026-01-01')
            ->set('categoryId', $food->id)
            ->call('openExport')
            ->assertSet('exportPreset', 'custom')
            ->assertSet('exportFrom', '2026-01-01')
            ->assertSet('exportTo', $this->today()->toDateString())
            ->assertSee('Filter aktif ikut diterapkan')
            ->assertViewHas('exportUrl', fn (string $url) => str_contains($url, 'category_id='.$food->id));
    }

    public function test_csv_export_applies_optional_filters_within_the_users_own_data(): void
    {
        $user = $this->provisionedUser();
        $bca = $this->openAccount($user, 'BCA', 'BANK', 'BCA', 1_000_000);
        $this->expense($user, $bca, 25_000, 'FOOD');
        $this->income($user, $bca, 7_000_000, 'SALARY');
        $other = $this->provisionedUser();
        $otherFood = $this->category($other, 'FOOD');
        $this->expense($other, $this->openAccount($other, 'Rahasia', 'CASH', null, 500_000), 99_000, 'FOOD');

        $today = $this->today()->toDateString();
        $this->actingAs($user);

        $csv = $this->get("/export/transactions.csv?from=2000-01-01&to={$today}&intent=EXPENSE")->assertOk()->streamedContent();
        $this->assertSame(2, substr_count($csv, "\n"), 'Header + the one expense.');
        $this->assertStringContainsString('25000.00', $csv);
        $this->assertStringNotContainsString('7000000.00', $csv);

        $csv = $this->get("/export/transactions.csv?from=2000-01-01&to={$today}&category_id=".$this->category($user, 'SALARY')->id)->assertOk()->streamedContent();
        $this->assertStringContainsString('7000000.00', $csv);
        $this->assertStringNotContainsString('25000.00', $csv);

        // Another tenant's category id matches nothing of this user's, and never leaks theirs.
        $csv = $this->get("/export/transactions.csv?from=2000-01-01&to={$today}&category_id={$otherFood->id}")->assertOk()->streamedContent();
        $this->assertSame(1, substr_count($csv, "\n"), 'Header only.');
        $this->assertStringNotContainsString('99000', $csv);

        $this->get("/export/transactions.csv?from=2000-01-01&to={$today}&intent=BOGUS")->assertSessionHasErrors('intent');
    }
}
