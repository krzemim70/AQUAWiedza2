<?php

use App\Domain\Advisor\Actions\ExportCreatorBundle;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Actions\ReviewSimulationFact;
use App\Domain\KnowledgeBase\Actions\SaveSimulationFact;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SimulationFact;
use App\Domain\Settings\ChangeSetting;
use App\Domain\Settings\ChangeSettingData;
use App\Domain\Settings\SettingKey;
use App\Filament\Resources\SimulationFacts\Pages\ManageSimulationFacts;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    app(ImportPackage::class)->handle(kbPackage());
});

function simulationFactForm(): array
{
    $batch = app(Catalog::class)->activeBatchId();

    return [
        'batch_id' => $batch,
        'entry_id' => Entry::query()->inBatch($batch)
            ->whereHas('record', fn ($query) => $query->where('legacy_id', 'FL0001'))->firstOrFail()->id,
        'feature' => 'growth',
        'period' => 'threeMonths',
        'min' => 8,
        'max' => 10,
        'conditions' => '{"light_hours":{"min":7,"max":8}}',
        'initial' => '{"stage":"młoda kępa","size_cm":4}',
        'source_ref' => 'Publikacja testowa, tabela 1',
        'evidence_quote' => 'W próbie kępy osiągnęły 8–10 cm.',
    ];
}

it('rejects whitespace-only evidence or initial stage', function (string $field, string $value) {
    shopSetting(SettingKey::CreatorSimulation, true);
    $admin = User::factory()->create(['is_admin' => true]);

    try {
        app(SaveSimulationFact::class)->handle($admin, [...simulationFactForm(), $field => $value]);
        $this->fail('Pusta treść przeszła walidację.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }
})->with([
    ['source_ref', "\u{00A0}"],
    ['evidence_quote', " \u{00A0}\t"],
    ['initial', '{"stage":"\u00a0","size_cm":4}'],
    ['source_ref', "\u{2003}"],
    ['evidence_quote', "\u{2003}"],
    ['initial', '{"stage":"\u2003","size_cm":4}'],
]);

it('guards the editor, moderation and bundle projection with the rollout setting and editorial permission', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $reader = aquarist();
    $save = app(SaveSimulationFact::class);
    $review = app(ReviewSimulationFact::class);
    $data = simulationFactForm();
    shopSetting(SettingKey::CreatorSimulation, false);
    Filament::setCurrentPanel('admin');
    $this->actingAs($admin, 'admin');
    Livewire::test(ManageSimulationFacts::class)->assertForbidden();
    expect(fn () => $save->handle($admin, $data))->toThrow(AuthorizationException::class)
        ->and(app(ExportCreatorBundle::class)->handle())->not->toHaveKey('simulationFacts');

    $this->travel(2)->seconds();
    shopSetting(SettingKey::CreatorSimulation, true);
    $this->actingAs($reader, 'admin');
    Livewire::test(ManageSimulationFacts::class)->assertForbidden();
    expect(fn () => $save->handle($reader, $data))->toThrow(AuthorizationException::class);
    $fact = $save->handle($admin, $data);
    expect(fn () => $review->handle($reader, $fact, true, $fact->revision))->toThrow(AuthorizationException::class);
    $fact = $review->handle($admin, $fact, true, $fact->revision);
    expect(fn () => $review->handle($reader, $fact, false, $fact->revision))->toThrow(AuthorizationException::class)
        ->and(fn () => $save->handle($reader, [...$data, 'revision' => $fact->revision], $fact))->toThrow(AuthorizationException::class)
        ->and($fact->verified_by)->toBe($admin->id);

    app(ChangeSetting::class)->handle(new ChangeSettingData(
        $admin, SettingKey::CreatorSimulation, false, 'Wyłączenie fikstury',
    ));
    expect(fn () => $review->handle($admin, $fact, false, $fact->revision))->toThrow(AuthorizationException::class)
        ->and(app(Catalog::class)->simulationFacts($data['batch_id']))->toBe([])
        ->and(app(ExportCreatorBundle::class)->handle())->not->toHaveKey('simulationFacts');
});

it('publishes the matching batch only and versions approval, edits and withdrawal', function () {
    shopSetting(SettingKey::CreatorSimulation, true);
    $admin = User::factory()->create(['is_admin' => true]);
    $save = app(SaveSimulationFact::class);
    $review = app(ReviewSimulationFact::class);
    $export = app(ExportCreatorBundle::class);
    $data = simulationFactForm();
    $data['conditions'] = '{"light_hours":{"min":7,"max":8},"water_change":true,"filter_type":"gąbkowy"}';
    expect(fn () => $save->handle($admin, $data))->toThrow(ValidationException::class, 'Podaj polskie etykiety pól: filter_type.');
    $data['labels'] = '{"filter_type":"Rodzaj filtra"}';
    $empty = $export->version();

    $draft = $save->handle($admin, $data);
    expect($export->version())->toBe($empty)
        ->and($export->handle()['simulationFacts'])->toBe([]);

    $approved = $review->handle($admin, $draft, true, $draft->revision);
    $first = $export->version();
    expect($first)->not->toBe($empty)
        ->and($save->handle($admin, [...$data, 'revision' => $approved->revision], $approved)->status)->toBe(RecordSpecStatus::Verified)
        ->and($export->version())->toBe($first);
    $this->get(route('creator.bundle', ['version' => $first]))
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('version', $first)
        ->assertJsonPath('simulationFacts.0.subject', 'flora:FL0001')
        ->assertJsonPath('simulationFacts.0.batchId', $data['batch_id'])
        ->assertJsonPath('simulationFacts.0.unit', 'cm')
        ->assertJsonPath('simulationFacts.0.labels.filter_type', 'Rodzaj filtra')
        ->assertJsonPath('simulationFacts.0.quote', $data['evidence_quote'])
        ->assertJsonMissingPath('simulationFacts.0.verified_by');

    $edited = $save->handle($admin, [...$data, 'revision' => $approved->revision, 'evidence_quote' => 'Uściślony cytat.'], $approved);
    expect($edited->status)->toBe(RecordSpecStatus::Draft)
        ->and($edited->verified_by)->toBeNull()
        ->and($export->version())->toBe($empty)
        ->and(fn () => $review->handle($admin, $edited, true, $draft->revision))->toThrow(ValidationException::class);
    $this->get(route('creator.bundle', ['version' => $first]))->assertRedirect(route('creator.bundle', ['version' => $empty]));
    $approved = $review->handle($admin, $edited, true, $edited->revision);
    $second = $export->version();
    expect($second)->not->toBe($first)
        ->and($export->handle()['simulationFacts'][0]['quote'])->toBe('Uściślony cytat.');

    $nextPackage = kbPackage();
    file_put_contents($nextPackage.'/opisy_flora.json.php', "\n", FILE_APPEND);
    app(ImportPackage::class)->handle($nextPackage);
    $newBatch = app(Catalog::class)->activeBatchId();
    expect($newBatch)->not->toBe($data['batch_id'])
        ->and($export->handle()['simulationFacts'])->toBe([])
        ->and($export->handle($data['batch_id'])['simulationFacts'][0]['id'])->toBe($approved->id)
        ->and(fn () => $save->handle($admin, [...$data, 'batch_id' => $newBatch]))->toThrow(ValidationException::class);

    $historicalVersion = $export->version($data['batch_id']);
    $withdrawn = $review->handle($admin, $approved, false, $approved->revision);
    expect($withdrawn->status)->toBe(RecordSpecStatus::Disabled)
        ->and($withdrawn->verified_at)->toBeNull()
        ->and($export->version($data['batch_id']))->not->toBe($historicalVersion)
        ->and($export->handle($data['batch_id'])['simulationFacts'])->toBe([]);
});

it('requires a valid source, initial state and measured criteria for maturation', function () {
    shopSetting(SettingKey::CreatorSimulation, true);
    $admin = User::factory()->create(['is_admin' => true]);
    $save = app(SaveSimulationFact::class);
    $data = simulationFactForm();

    expect(fn () => $save->handle($admin, [...$data, 'initial' => '{"stage":"młoda kępa"}']))->toThrow(ValidationException::class)
        ->and(fn () => $save->handle($admin, [...$data, 'evidence_quote' => '  ']))->toThrow(ValidationException::class)
        ->and(fn () => $save->handle($admin, [...$data, 'conditions' => '{"ph":{"min":9,"max":7}}']))->toThrow(ValidationException::class)
        ->and(fn () => $save->handle($admin, [
            ...$data, 'entry_id' => null, 'feature' => 'maturation', 'stage' => 'Etap pomiarowy', 'initial' => '{"stage":"start"}',
        ]))->toThrow(ValidationException::class);
});

it('creates, edits, approves and withdraws a fact through the editorial screen', function () {
    shopSetting(SettingKey::CreatorSimulation, true);
    $this->actingAs(User::factory()->admin()->create(), 'admin');
    Filament::setCurrentPanel('admin');
    $data = simulationFactForm();

    Livewire::test(ManageSimulationFacts::class)
        ->mountAction(TestAction::make('create')->table())
        ->fillForm(['batch_id' => $data['batch_id'], 'feature' => $data['feature']])
        ->fillForm(array_diff_key($data, ['batch_id' => true, 'feature' => true]))
        ->callMountedAction()->assertHasNoActionErrors();
    $fact = SimulationFact::query()->sole();
    Livewire::test(ManageSimulationFacts::class)
        ->callAction(TestAction::make('edit')->table($fact), ['evidence_quote' => 'Cytat po korekcie.'])->assertHasNoActionErrors();
    expect($fact->refresh()->evidence_quote)->toBe('Cytat po korekcie.');
    Livewire::test(ManageSimulationFacts::class)
        ->callAction(TestAction::make('verify')->table($fact))->assertHasNoActionErrors();
    expect($fact->refresh()->status)->toBe(RecordSpecStatus::Verified);
    Livewire::test(ManageSimulationFacts::class)
        ->callAction(TestAction::make('withdraw')->table($fact))->assertHasNoActionErrors();
    expect($fact->refresh()->status)->toBe(RecordSpecStatus::Disabled);
});
