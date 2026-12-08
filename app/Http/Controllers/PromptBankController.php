<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Prompt;
use App\Services\GeoVis\PromptBank\PromptBankService;
use App\Services\GeoVis\PromptBank\PromptCanonicalizer;
use App\Services\GeoVis\PromptBank\PromptTemplateSet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The prompt-bank editor: the prompts page is read-only no more.
 *
 * Add / edit / delete one prompt at a time, bulk import (file or
 * pasted JSON), and export of the active bank. Every lookup is scoped
 * to the brand — a prompt from another brand is a 404.
 *
 * The measurement record is frozen: a prompt that already has probe
 * runs can neither be edited nor deleted (its text is part of the
 * record). Add a new prompt instead.
 *
 * The service layer does the real work (PromptBankService::addManual,
 * importRows/importFile, exportBank); this controller is validation,
 * scoping, and flash copy only. No new tables, no probing changes.
 *
 * Route parameters carry the prompt uuid (that is what the stats rows
 * the prompts page renders carry), never the integer id.
 */
class PromptBankController extends Controller
{
    /**
     * A prompt with runs is part of the measurement record — frozen.
     */
    public const FROZEN_MESSAGE = 'This prompt already has runs — its text is part of the record. Add a new prompt instead.';

    public function store(Brand $brand, Request $request, PromptBankService $bank): RedirectResponse
    {
        $validated = $request->validate($this->promptRules($brand));

        try {
            $prompt = $bank->addManual($brand, $validated['text'], [
                'topic_id' => $validated['topic_id'] ?? null,
                'intent' => $validated['intent'] ?? null,
                'tier' => $validated['tier'] ?? 'full',
                'language' => $validated['language'] ?? 'en',
            ]);
        } catch (InvalidArgumentException $exception) {
            // Duplicates (and empty/overlong text) surface here —
            // validation errors, not a 500.
            return redirect()->back()->withErrors(['text' => $exception->getMessage()])->withInput();
        }

        return redirect()->back()->with(
            'status',
            __('Prompt added to bank version :version.', ['version' => $prompt->bank_version]),
        );
    }

    public function update(Brand $brand, string $prompt, Request $request, PromptBankService $bank): RedirectResponse
    {
        $record = $this->resolvePrompt($brand, $prompt);

        if ($record->probeRuns()->exists()) {
            return redirect()->back()->with('prompt_error', __(self::FROZEN_MESSAGE));
        }

        $validated = $request->validate($this->promptRules($brand));

        // Duplicates against the other prompts in the same bank
        // version (canonical-hash, excluding self) — same rule the
        // service applies on add.
        $hash = PromptCanonicalizer::hash($validated['text']);
        $duplicate = $brand->prompts()
            ->where('bank_version', $record->bank_version)
            ->where('id', '!=', $record->id)
            ->get()
            ->first(fn (Prompt $other): bool => PromptCanonicalizer::hash($other->canonical_text) === $hash);
        if ($duplicate !== null) {
            return redirect()->back()
                ->withErrors(['text' => __(
                    'Prompt already exists in bank version :version (id :id).',
                    ['version' => $record->bank_version, 'id' => $duplicate->id],
                )])
                ->withInput();
        }

        $record->update([
            'canonical_text' => trim($validated['text']),
            'intent_class' => $validated['intent'] ?? null,
            'tier' => $validated['tier'] ?? 'full',
            'language' => $validated['language'] ?? 'en',
            'topic_id' => $validated['topic_id'] ?? null,
        ]);

        // The branded badge and entities derive from the text — an
        // edit that adds or removes the brand name must recompute
        // them, or the prompt would keep its old classification.
        $bank->reclassify($record, trim($validated['text']));

        return redirect()->back()->with('status', __('Prompt updated.'));
    }

    public function destroy(Brand $brand, string $prompt): RedirectResponse
    {
        $record = $this->resolvePrompt($brand, $prompt);

        if ($record->probeRuns()->exists()) {
            return redirect()->back()->with('prompt_error', __(self::FROZEN_MESSAGE));
        }

        $record->delete();

        return redirect()->back()->with('status', __('Prompt deleted.'));
    }

    public function destroySelected(Brand $brand, Request $request): RedirectResponse
    {
        $request->validate(['prompt_ids' => ['required', 'string', 'json']]);
        // A single field prevents PHP max_input_vars truncating a large selection.
        $validated = Validator::make(['prompt_ids' => json_decode($request->input('prompt_ids'), true)], [
            'prompt_ids' => ['required', 'array', 'list', 'min:1'],
            'prompt_ids.*' => ['required', 'uuid', 'distinct', Rule::exists('prompts', 'uuid')->where('brand_id', $brand->id)],
        ])->validate();

        $count = DB::transaction(static function () use ($brand, $validated): int {
            $prompts = $brand->prompts()->withExists('probeRuns')->whereIn('uuid', $validated['prompt_ids'])->lockForUpdate()->get();
            if ($prompts->count() !== count($validated['prompt_ids'])) {
                throw ValidationException::withMessages(['prompt_ids' => __('The prompt selection changed. Reload the page and try again.')]);
            }
            if ($prompts->contains(fn (Prompt $prompt): bool => (bool) $prompt->probe_runs_exists)) {
                throw ValidationException::withMessages(['prompt_ids' => __(self::FROZEN_MESSAGE)]);
            }
            if ($brand->active_bank_version !== null) {
                $activeSelected = $prompts->where('bank_version', $brand->active_bank_version)->count();
                if ($activeSelected > 0 && $activeSelected === $brand->prompts()->where('bank_version', $brand->active_bank_version)->count()) {
                    throw ValidationException::withMessages(['prompt_ids' => __('Keep at least one prompt in the active bank.')]);
                }
            }

            return $brand->prompts()->whereIn('id', $prompts->modelKeys())->delete();
        });

        return redirect()->back()->with('status', __(':count prompts deleted.', ['count' => $count]));
    }

    public function import(Brand $brand, Request $request, PromptBankService $bank): RedirectResponse
    {
        $validated = $request->validate([
            'import_file' => ['nullable', 'file', 'extensions:json,csv', 'max:5120'],
            'pasted_json' => ['nullable', 'string', 'required_without:import_file'],
        ]);

        try {
            if ($request->hasFile('import_file')) {
                // The uploaded file wins when both a file and pasted
                // text are given.
                $result = $this->importUploadedFile($bank, $brand, $request);
            } else {
                $decoded = json_decode((string) $validated['pasted_json'], true);
                if (! is_array($decoded)) {
                    return redirect()->back()
                        ->withErrors(['pasted_json' => __('Pasted text is not valid JSON.')])
                        ->withInput();
                }
                $result = $bank->importRows($brand, $decoded);
            }
        } catch (InvalidArgumentException $exception) {
            return redirect()->back()->withErrors(['import_file' => $exception->getMessage()])->withInput();
        }

        return redirect()->back()->with('status', $this->importSummary($brand, $result));
    }

    public function export(Brand $brand, PromptBankService $bank): StreamedResponse|RedirectResponse
    {
        try {
            $data = $bank->exportBank($brand);
        } catch (InvalidArgumentException $exception) {
            return redirect()->back()->with('prompt_error', $exception->getMessage());
        }

        $filename = sprintf(
            'geovis-prompt-bank-%s-%s.json',
            Str::slug($brand->name),
            $data['bank_version'],
        );

        return response()->streamDownload(
            static function () use ($data): void {
                echo (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            },
            $filename,
            ['Content-Type' => 'application/json'],
        );
    }

    /**
     * The prompt the route names, scoped to this brand. The route
     * carries the uuid (what the prompts page renders); a prompt from
     * another brand — or a made-up uuid — is a 404.
     */
    private function resolvePrompt(Brand $brand, string $value): Prompt
    {
        $prompt = $brand->prompts()->where('uuid', trim($value))->first();
        abort_if($prompt === null, 404);

        return $prompt;
    }

    /**
     * @return array<string, mixed>
     */
    private function promptRules(Brand $brand): array
    {
        return [
            'text' => ['required', 'string', 'max:2000'],
            'intent' => ['nullable', 'string', Rule::in(PromptTemplateSet::INTENTS)],
            'tier' => ['nullable', 'string', Rule::in(PromptBankService::TIERS)],
            'language' => ['nullable', 'string', Rule::in(app(PromptBankService::class)->languagesForBrand($brand))],
            'topic_id' => ['nullable', 'integer', Rule::exists('topics', 'id')->where('brand_id', $brand->id)],
        ];
    }

    /**
     * @return array{version: string, total: int, core: int, full: int, duplicates_dropped: int, truncated: int, intents: array<string, int>, branded: int, unbranded: int, skipped: list<string>, terms_applied: bool}
     */
    private function importUploadedFile(PromptBankService $bank, Brand $brand, Request $request): array
    {
        $file = $request->file('import_file');
        // importFile dispatches on extension, so the temp path must
        // keep one — the raw upload tmp path has none.
        $extension = mb_strtolower((string) $file->getClientOriginalExtension());
        $stored = $file->storeAs('prompt-bank-imports', Str::uuid().'.'.$extension, 'local');

        try {
            return $bank->importFile($brand, Storage::disk('local')->path($stored));
        } finally {
            Storage::disk('local')->delete($stored);
        }
    }

    /**
     * @param  array{version: string, total: int, core: int, full: int, duplicates_dropped: int, skipped: list<string>}  $result
     */
    private function importSummary(Brand $brand, array $result): string
    {
        $summary = __(
            'Imported bank :version for ":brand": :total prompts (:core core / :full full), :duplicates duplicates dropped. Bank :active_version is now active.',
            [
                'version' => $result['version'],
                'brand' => $brand->name,
                'total' => $result['total'],
                'core' => $result['core'],
                'full' => $result['full'],
                'duplicates' => $result['duplicates_dropped'],
                'active_version' => $result['version'],
            ],
        );

        $skipped = $result['skipped'] ?? [];
        if ($skipped !== []) {
            $shown = array_map(
                fn (string $reason): string => $this->translateSkippedReason($reason),
                array_slice($skipped, 0, 3),
            );
            $summary .= ' '.__('Skipped :count (:reasons).', [
                'count' => count($skipped),
                'reasons' => implode('; ', $shown)
                    .(count($skipped) > 3 ? '; '.__('and :count more', ['count' => count($skipped) - 3]) : ''),
            ]);
        }

        return $summary;
    }

    private function translateSkippedReason(string $reason): string
    {
        if (preg_match('/^row (\d+): not an object$/', $reason, $matches) === 1) {
            return __('row :row: not an object', ['row' => $matches[1]]);
        }
        if (preg_match('/^row (\d+): empty text$/', $reason, $matches) === 1) {
            return __('row :row: empty text', ['row' => $matches[1]]);
        }
        if (preg_match('/^row (\d+): exceeds (\d+) characters$/', $reason, $matches) === 1) {
            return __('row :row: exceeds :max characters', ['row' => $matches[1], 'max' => $matches[2]]);
        }
        if (preg_match('/^row (\d+): unknown intent "(.+)"$/', $reason, $matches) === 1) {
            return __('row :row: unknown intent ":intent"', ['row' => $matches[1], 'intent' => $matches[2]]);
        }
        if (preg_match('/^row (\d+): unknown tier "(.+)"$/', $reason, $matches) === 1) {
            return __('row :row: unknown tier ":tier"', ['row' => $matches[1], 'tier' => $matches[2]]);
        }

        return $reason;
    }
}
