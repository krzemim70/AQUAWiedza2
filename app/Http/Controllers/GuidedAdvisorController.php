<?php

namespace App\Http\Controllers;

use App\Domain\Advisor\Actions\FindProduct;
use App\Domain\Advisor\Actions\RunGuidedAdvisor;
use App\Domain\Advisor\Engine\Answer;
use App\Domain\Advisor\Engine\FishBand;
use App\Domain\Advisor\Engine\InvalidAnswers;
use App\Domain\Advisor\Engine\Option;
use App\Domain\Advisor\Engine\PhBand;
use App\Domain\Advisor\Engine\Question;
use App\Domain\Advisor\Engine\Result;
use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Advisor\Engine\TemperatureBand;
use App\Domain\Advisor\Engine\Verification;
use App\Domain\Advisor\GuidedStep;
use App\Domain\Analytics\Models\FunnelEvent;
use App\Domain\Aquarium\Models\TankType;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\AdvisorReturn;
use App\Http\Analytics\WebAnalytics;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use JsonException;

class GuidedAdvisorController
{
    public function __construct(
        private RunGuidedAdvisor $run,
        private Catalog $catalog,
        private StructuredSpecs $structuredSpecs,
    ) {}

    public function show(Request $request, FindProduct $find, Settings $settings): View|RedirectResponse
    {
        try {
            [$batch, $answers, $carry] = $this->state($request);
            $guided = $this->run->handle($answers, $batch);
        } catch (DecryptException|JsonException|InvalidAnswers) {
            return $this->restart();
        }

        $step = $guided->step;
        if ($answers === [] && $step instanceof Question) {
            app(WebAnalytics::class)->record(FunnelEvent::AdvisorStart, ['mode' => 'guided'], $request);
        } elseif ($step instanceof Result || $step instanceof Verification) {
            app(WebAnalytics::class)->record(FunnelEvent::AdvisorResult, ['mode' => 'guided'], $request);
        }
        $params = $this->parameters($guided->batch, $carry ?: $guided->answers);
        $query = $request->query('q');
        $phrase = is_string($query) ? trim($query) : '';
        $searchMin = (int) $settings->get(SettingKey::SearchMinChars);
        $phraseTooShort = mb_strlen(Catalog::fold($phrase)) < $searchMin;
        $hits = $step instanceof Question && $step->search && ! $phraseTooShort ? $find->handle($phrase, $guided->batch) : [];
        $entries = $this->entries($guided);
        $faunaIds = [];
        foreach ($entries as $entry) {
            if ($entry instanceof CatalogEntry && $entry->area === Area::Fauna) {
                $faunaIds[] = $entry->id;
            }
        }
        $faunaSpecs = $this->structuredSpecs->forRecords(Area::Fauna, array_values(array_unique($faunaIds)));
        $profile = [];
        foreach ($guided->questions as $i => $question) {
            $code = $guided->answers[$i]->code;
            $label = $question->search
                ? ($entries[$code]->name ?? $code)
                : (array_find($question->options, fn (Option $option) => $option->code === $code)->label ?? $code);
            $profile[] = ['question' => $question->text, 'answer' => $label];
        }

        $tank = [];
        foreach ($guided->answers as $answer) {
            $key = match ($answer->key) {
                'volume', 'verify.volume' => 'volume',
                'type', 'verify.type' => 'type',
                default => null,
            };
            if ($key !== null) {
                $tank[] = new Answer($key, $answer->code);
            }
        }

        return view('advisor.guided', [
            'step' => $step,
            'profile' => $profile,
            'entries' => $entries,
            'faunaSpecs' => $faunaSpecs,
            'params' => $params,
            'catalogBackTo' => AdvisorReturn::results($request->getRequestUri()),
            'backUrl' => $answers === [] ? null : route('advisor.guided', $this->parameters($guided->batch, array_slice($answers, 0, -1))),
            'nextAreaUrl' => route('advisor.guided', count($tank) === 2 ? $this->parameters($guided->batch, $tank) : []),
            'saveTankUrl' => route('aquarium.index', $this->tankPrefill($guided)).'#add-heading',
            'carryingTank' => $carry !== [],
            'phrase' => $phrase,
            'phraseTooShort' => $phraseTooShort,
            'searchMin' => $searchMin,
            'hits' => $hits,
        ]);
    }

    public function answer(Request $request): RedirectResponse
    {
        $key = $request->input('key');
        $code = $request->input('code');
        $answer = new Answer(is_string($key) ? $key : '', is_string($code) ? $code : '');

        try {
            [$batch, $answers, $carry] = $this->state($request);
            $guided = $this->run->handle($answers, $batch, $answer);
        } catch (DecryptException|JsonException|InvalidAnswers) {
            return $this->restart();
        }

        if ($guided->rejection !== null) {
            $token = $request->query('s');
            $params = is_string($token) ? ['s' => $token] : $this->parameters($guided->batch, $guided->answers);
            $q = $request->query('q');
            if ($guided->step instanceof Question && $guided->step->search && is_string($q)) {
                $params['q'] = $q;
            }

            return redirect()->route('advisor.guided', $params, 303)->with('advisorRejection', $guided->rejection);
        }

        if ($carry !== [] && $answer->code !== 'find') {
            try {
                $guided = $this->run->handle([...$guided->answers, ...$carry], $guided->batch);
            } catch (InvalidAnswers) {
                // Nowy obszar może mieć inny zestaw typów akwarium.
            }
        }

        return redirect()->route('advisor.guided', $this->parameters($guided->batch, $guided->answers), 303);
    }

    /** @return array{?int, list<Answer>, list<Answer>} */
    private function state(Request $request): array
    {
        if (! $request->query->has('s')) {
            return [null, [], []];
        }
        $token = $request->query('s');
        if (! is_string($token)) {
            throw new InvalidAnswers('Nieprawidłowy zapis doboru.');
        }

        $state = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($state) || ! array_key_exists('batch', $state) || ($state['batch'] !== null && (! is_int($state['batch']) || $state['batch'] < 1))
            || ! is_array($state['answers'] ?? null) || ! array_is_list($state['answers'])) {
            throw new InvalidAnswers('Nieprawidłowy zapis doboru.');
        }

        $answers = [];
        foreach ($state['answers'] as $item) {
            if (! is_array($item) || ! is_string($item['key'] ?? null) || ! is_string($item['code'] ?? null)) {
                throw new InvalidAnswers('Nieprawidłowy zapis odpowiedzi.');
            }
            $answers[] = new Answer($item['key'], $item['code']);
        }

        // Sam litraż i typ oznaczają profil do przejęcia po wybraniu celu.
        if (array_map(fn (Answer $answer) => $answer->key, $answers) === ['volume', 'type']) {
            return [$state['batch'], [], $answers];
        }

        return [$state['batch'], $answers, []];
    }

    /**
     * @param  list<Answer>  $answers
     * @return array{s: string}
     */
    private function parameters(?int $batch, array $answers): array
    {
        return ['s' => Crypt::encryptString(json_encode(['batch' => $batch, 'answers' => $answers], JSON_THROW_ON_ERROR))];
    }

    /** @return array<string, CatalogEntry|null> */
    private function entries(GuidedStep $guided): array
    {
        $step = $guided->step;
        $entries = [];
        $cards = match (true) {
            $step instanceof Result => $step->cards,
            $step instanceof Verification => array_filter([$step, $step->alternative, $step->correction]),
            default => [],
        };
        foreach ($cards as $card) {
            $entries[$card->area->value.':'.$card->id] = $this->catalog->find(Area::from($card->area->value), $card->id, $guided->batch);
        }

        $record = array_find($guided->answers, fn (Answer $answer) => $answer->key === 'record');
        if ($record !== null && ! array_key_exists($record->code, $entries)) {
            [$area, $id] = explode(':', $record->code, 2);
            $entries[$record->code] = $this->catalog->find(Area::from($area), $id, $guided->batch);
        }

        return $entries;
    }

    /** @return array<string, string> */
    private function tankPrefill(GuidedStep $guided): array
    {
        $prefill = [];
        foreach ($guided->questions as $i => $question) {
            if ($question->search) {
                continue;
            }
            $answer = $guided->answers[$i] ?? null;
            if ($answer === null || $answer->code === 'unknown' || $answer->code === 'fit') {
                continue;
            }
            $label = array_find($question->options, fn (Option $option) => $option->code === $answer->code)?->label;
            if ($label === null) {
                continue;
            }

            if (in_array($question->key, ['volume', 'verify.volume'], true)) {
                $band = TankBand::fromLabel($label);
                if ($band !== null) {
                    $prefill['wielkosc'] = $band->value;
                }
            } elseif (in_array($question->key, ['type', 'verify.type'], true)) {
                if (TankType::tryFrom($label) !== null) {
                    $prefill['typ'] = $label;
                }
            } elseif ($question->key === 'fauna.size') {
                $band = FishBand::fromLabel($label);
                if ($band !== null) {
                    $prefill['ryby'] = $band->value;
                }
            } elseif (in_array($question->key, ['fauna.temperature', 'verify.temperature'], true)) {
                $band = TemperatureBand::fromLabel($label);
                if ($band !== null) {
                    $prefill['temperatura'] = $band->value;
                }
            } elseif (in_array($question->key, ['fauna.ph', 'verify.ph'], true)) {
                $band = PhBand::fromLabel($label);
                if ($band !== null) {
                    $prefill['ph'] = $band->value;
                }
            }
        }

        return $prefill;
    }

    private function restart(): RedirectResponse
    {
        return redirect()->route('advisor.guided', [], 303)->with('advisorStatus', 'Nie udało się odczytać zapisu doboru. Możesz zacząć od nowa.');
    }
}
