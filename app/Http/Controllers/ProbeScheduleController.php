<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\ProbeSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProbeScheduleController extends Controller
{
    public function store(Brand $brand, Request $request): RedirectResponse
    {
        $data = $request->validate([
            'bank_version' => ['required', Rule::in($brand->prompts()->distinct()->pluck('bank_version')->all())],
            'assistant' => ['required', Rule::in(ProbeRun::ASSISTANTS)],
            'scope' => ['required', Rule::in(['core', 'full'])],
            'repeats' => ['required', 'integer', 'between:1,10'],
            'frequency' => ['required', Rule::in(['daily', 'weekly'])],
            'weekday' => ['required_if:frequency,weekly', 'nullable', 'integer', 'between:0,6'],
            'time' => ['required', 'date_format:H:i'],
            'timezone' => ['required', 'timezone'],
        ]);
        $prompts = $brand->prompts()->where('bank_version', $data['bank_version']);
        if ($data['scope'] === 'core') {
            $prompts->where('tier', 'core');
        }
        if (! $prompts->exists()) {
            return back()->withErrors(['scope' => __('The selected prompt set is empty.')]);
        }
        $schedule = new ProbeSchedule($data + ['brand_id' => $brand->id, 'enabled' => true]);
        $schedule->next_run_at = $schedule->nextOccurrence();
        $schedule->save();

        return back()->with('probe_status', __('Schedule saved. It will run at the next scheduled time.'));
    }

    public function toggle(Brand $brand, ProbeSchedule $schedule): RedirectResponse
    {
        abort_unless($schedule->brand_id === $brand->id, 404);
        $schedule->enabled = ! $schedule->enabled;
        if ($schedule->enabled) {
            $schedule->next_run_at = $schedule->nextOccurrence();
        }
        $schedule->save();

        return back()->with('probe_status', $schedule->enabled ? __('Schedule resumed.') : __('Schedule paused.'));
    }

    public function destroy(Brand $brand, ProbeSchedule $schedule): RedirectResponse
    {
        abort_unless($schedule->brand_id === $brand->id, 404);
        $schedule->delete();

        return back()->with('probe_status', __('Schedule deleted.'));
    }
}
