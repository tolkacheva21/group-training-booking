<?php

namespace App\Http\Controllers;

use App\Models\Status;
use App\Models\Workout;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class StatisticsController extends Controller
{
    public function __invoke(Request $request): View
    {
        $filters = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $timezone = DisplayTime::timezone();
        $month = $filters['month'] ?? now($timezone)->format('Y-m');
        $start = CarbonImmutable::parse($month.'-01', $timezone);

        $approvedWorkouts = Workout::query()->approved()->notCancelled();
        $workouts = (clone $approvedWorkouts)
            ->where('workout_start', '>=', $start->utc())
            ->where('workout_start', '<', $start->addMonth()->utc());

        $applications = DB::table('records')
            ->join('statuses', 'statuses.id', '=', 'records.status_id')
            ->select('records.workout_id', 'records.user_id')
            ->selectRaw('0 as cancelled_by_visitor')
            ->selectRaw('case when statuses.name != ? then records.attendance end as attendance', [Status::Rejected])
            ->unionAll(DB::table('booking_cancellations')
                ->select('workout_id', 'user_id', 'cancelled_by_visitor')
                ->selectRaw('null as attendance'));

        $bookings = DB::query()->fromSub($applications, 'applications');
        $monthly = (clone $bookings)
            ->whereIn('workout_id', (clone $workouts)->select('id'));

        $totals = (clone $monthly)->selectRaw('count(*) as bookings, count(distinct user_id) as visitors')
            ->selectRaw('count(case when cancelled_by_visitor = ? then 1 end) as cancellations', [true])
            ->selectRaw('count(distinct case when cancelled_by_visitor = ? then user_id end) as cancelling_visitors', [true])
            ->selectRaw('count(case when attendance = ? then 1 end) as attended', ['present'])
            ->selectRaw('count(case when attendance = ? then 1 end) as no_shows', ['absent'])
            ->first();

        $workoutCount = $workouts->count();
        $average = $workoutCount > 0 ? $totals->bookings / $workoutCount : 0;

        $previousWorkouts = $approvedWorkouts
            ->where('workout_start', '>=', $start->subMonths(12)->utc())
            ->where('workout_start', '<', $start->utc());
        $averageMonthlyVisitors = (clone $bookings)
            ->joinSub($previousWorkouts->select('id', 'workout_start'), 'past_workouts', 'past_workouts.id', '=', 'applications.workout_id')
            ->whereNotNull('applications.user_id')
            ->select('applications.user_id', 'past_workouts.workout_start')
            ->distinct()
            ->get()
            ->groupBy(fn ($booking) => DisplayTime::toLocal(CarbonImmutable::parse($booking->workout_start, 'UTC'))->format('Y-m'))
            ->sum(fn ($monthBookings) => $monthBookings->unique('user_id')->count()) / 12;

        $trainers = $monthly->join('workouts', 'workouts.id', '=', 'applications.workout_id')
            ->join('users', 'users.id', '=', 'workouts.trainer_id')
            ->groupBy('users.id', 'users.name')
            ->select('users.name')
            ->selectRaw('count(*) as bookings')
            ->orderByDesc('bookings')
            ->orderBy('users.name')
            ->get();

        return view('statistics.index', compact('month', 'totals', 'average', 'averageMonthlyVisitors', 'trainers'));
    }
}
