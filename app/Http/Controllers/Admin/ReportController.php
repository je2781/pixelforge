<?php

namespace App\Http\Controllers\Admin;

use App\Enums\GenerationStatus;
use App\Http\Controllers\Controller;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Support\Money;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Credit spend (what users were charged), provider cost (what Pixelforge
 * charged us) and profit, per UTC day and per user. Days are the UTC day a
 * generation completed, which is how Pixelforge bills, so the provider cost
 * column can be checked line by line against GET /v1/usage.
 */
class ReportController extends Controller
{
    private const MAX_DAYS = 92;

    public function __invoke(Request $request, PixelforgeClient $client): Response
    {
        Gate::authorize('view-admin-report');

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $to = Carbon::parse($validated['to'] ?? now('UTC')->toDateString(), 'UTC');
        $from = Carbon::parse($validated['from'] ?? $to->copy()->subDays(29)->toDateString(), 'UTC');
        $from = $from->max($to->copy()->subDays(self::MAX_DAYS - 1));

        $billed = Generation::query()
            ->where('status', GenerationStatus::Succeeded)
            ->whereBetween('billed_on', [$from->toDateString(), $to->toDateString()]);

        $byDayAndUser = (clone $billed)
            ->join('users', 'users.id', '=', 'generations.user_id')
            ->selectRaw('billed_on, user_id, users.name, users.email, count(*) as generations, sum(provider_cost_nano) as provider_nano, sum(charged_nano) as charged_nano')
            ->groupBy('billed_on', 'user_id', 'users.name', 'users.email')
            ->orderByDesc('billed_on')
            ->get()
            ->map(fn ($row) => $this->withProfit([
                'date' => Carbon::parse($row->billed_on)->toDateString(),
                'user' => ['id' => $row->user_id, 'name' => $row->name, 'email' => $row->email],
                'generations' => (int) $row->generations,
                'provider_nano' => (int) $row->provider_nano,
                'charged_nano' => (int) $row->charged_nano,
            ]));

        $usage = $this->pixelforgeUsage($client, $from, $to);

        $days = collect(CarbonPeriod::create($from, $to))->reverse()->values()->map(function (Carbon $day) use ($byDayAndUser, $usage) {
            $date = $day->toDateString();
            $rows = $byDayAndUser->where('date', $date);
            $reported = $usage['days'][$date] ?? null;

            return $this->withProfit([
                'date' => $date,
                'generations' => $rows->sum('generations'),
                'provider_nano' => $rows->sum('provider_nano'),
                'charged_nano' => $rows->sum('charged_nano'),
                'pixelforge_nano' => $reported['cost_nano'] ?? null,
                'pixelforge_generations' => $reported['generations'] ?? null,
            ]);
        });

        $byUser = $byDayAndUser->groupBy('user.id')->map(fn ($rows) => $this->withProfit([
            'user' => $rows->first()['user'],
            'generations' => $rows->sum('generations'),
            'provider_nano' => $rows->sum('provider_nano'),
            'charged_nano' => $rows->sum('charged_nano'),
        ]))->sortByDesc('charged_nano')->values();

        return Inertia::render('Admin/Report', [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $days,
            'users' => $byUser,
            'breakdown' => $byDayAndUser->values(),
            'totals' => $this->withProfit([
                'generations' => $days->sum('generations'),
                'provider_nano' => $days->sum('provider_nano'),
                'charged_nano' => $days->sum('charged_nano'),
                'pixelforge_nano' => $usage['total_nano'],
            ]),
            'usageError' => $usage['error'],
        ]);
    }

    /**
     * @return array{days: array<string, array{cost_nano: int, generations: int}>, total_nano: ?int, error: ?string}
     */
    private function pixelforgeUsage(PixelforgeClient $client, Carbon $from, Carbon $to): array
    {
        try {
            $usage = $client->usage($from->toDateString(), $to->toDateString());
        } catch (Throwable $e) {
            report($e);

            return ['days' => [], 'total_nano' => null, 'error' => 'Could not load GET /v1/usage: '.$e->getMessage()];
        }

        return [
            'days' => collect($usage['data'])->mapWithKeys(fn ($day) => [$day['date'] => [
                'cost_nano' => Money::fromDecimal($day['cost_usd']),
                'generations' => $day['generations'],
            ]])->all(),
            'total_nano' => Money::fromDecimal($usage['total']['cost_usd']),
            'error' => null,
        ];
    }

    /** @param  array<string, mixed>  $row */
    private function withProfit(array $row): array
    {
        return [...$row, 'profit_nano' => $row['charged_nano'] - $row['provider_nano']];
    }
}
