<?php

use App\Domain\Aquarium\Models\TankPlan;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->withoutVite();
    $dir = kbPackage();
    file_put_contents($dir.'/'.Area::Decorations->file(), "id\trodzaj\tprodukt\nDK0001\tSkały\tSkała testowa\n");
    app(ImportPackage::class)->handle($dir);
});

function creatorScenePayload(): array
{
    $anchor = ['area' => 'decorations', 'catalogId' => 'DK0001', 'z' => 0.5, 'rotationDeg' => 15];

    return [
        'name' => 'Plan z dwiema skałami',
        'type' => 'Roślinne',
        'size_band' => 'medium',
        'liters' => 110,
        'items' => [['area' => 'decorations', 'id' => 'DK0001', 'qty' => 2]],
        'scene_layout' => [
            'version' => 1,
            'tankGeometry' => ['mode' => 'dimensions', 'shape' => 'cuboid', 'length' => 80, 'width' => 35, 'height' => 40, 'deduct' => 2],
            'camera' => 'top',
            'light' => 'night',
            'period' => 'year',
            'objects' => [
                $anchor + ['instanceId' => 'skała-1', 'x' => 0.2],
                $anchor + ['instanceId' => 'skała-2', 'x' => 0.8],
            ],
        ],
    ];
}

function enableCreatorScene(): void
{
    shopSetting(SettingKey::CreatorExtended, true);
    shopSetting(SettingKey::CreatorStage3d, true);
}

it('round-trips both decorations and their positions and denies access to another account', function () {
    enableCreatorScene();
    $payload = creatorScenePayload();
    $user = aquarist();
    $id = $this->actingAs($user)->postJson(route('creator.save-plan'), $payload)->assertOk()
        ->assertJsonPath('sceneLayoutSaved', true)->json('planId');
    $open = route('creator.show', ['plan' => $id]);

    $read = fn () => $this->get($open)->assertOk()->viewData('config')['initialPlan'];
    expect($read()['scene_layout'])->toEqual($payload['scene_layout'])
        ->and($read()['items'])->toBe($payload['items']);

    $this->app['auth']->forgetGuards();
    $this->flushSession();
    $this->get($open)->assertNotFound();
    $this->actingAs($user);
    expect($read()['scene_layout']['objects'])->toEqual($payload['scene_layout']['objects']);

    $this->actingAs(aquarist())->get($open)->assertNotFound();
    $this->postJson(route('creator.save-plan'), ['replace_plan_id' => $id] + $payload)->assertNotFound();
    expect(TankPlan::findOrFail($id)->scene_layout)->toEqual($payload['scene_layout']);
});

it('requires both switches and preserves stored layouts while the extension is off', function () {
    $payload = creatorScenePayload();
    $this->actingAs(aquarist());
    shopSetting(SettingKey::CreatorExtended, true);
    shopSetting(SettingKey::CreatorStage3d, false);
    $id = $this->postJson(route('creator.save-plan'), $payload)->assertOk()
        ->assertJsonPath('sceneLayoutSaved', false)->json('planId');
    $plan = TankPlan::findOrFail($id);
    $open = route('creator.show', ['plan' => $id]);
    $config = $this->get($open)->assertOk()->assertDontSee('Historia edycji')->viewData('config');
    expect($plan->scene_layout)->toBeNull()->and($config['stage3d'])->toBeFalse()->and($config['extended'])->toBeTrue();

    $this->travel(2)->seconds();
    shopSetting(SettingKey::CreatorStage3d, true);
    $this->postJson(route('creator.save-plan'), [
        'replace_plan_id' => $id, 'replace_plan_revision' => $config['initialPlan']['revision'],
    ] + $payload)->assertOk()->assertJsonPath('sceneLayoutSaved', true);
    $stored = $plan->refresh()->scene_layout;
    $opened = $this->get($open)->assertOk()
        ->assertSee('Historia edycji')
        ->assertSee('Usuń wybraną sztukę')
        ->assertSee('Ponów')
        ->assertSee('<li data-stage-card', false)
        ->assertSee('<li :data-stage-card="!scene"', false)
        ->viewData('config');
    expect($opened['stage3d'])->toBeTrue();

    $this->travel(2)->seconds();
    shopSetting(SettingKey::CreatorExtended, false);

    $config = $this->get($open)->assertOk()->assertDontSee('Historia edycji')->viewData('config');
    expect($config['initialPlan']['scene_layout'])->toEqual($stored)
        ->and($config['extended'])->toBeFalse()
        ->and($config['initialPlan']['items'])->toBe($payload['items']);
    $payload['scene_layout']['objects'][0]['x'] = 0.3;
    $renamed = $this->postJson(route('creator.save-plan'), [
        'replace_plan_id' => $id, 'replace_plan_revision' => $opened['initialPlan']['revision'],
        'name' => 'Nowa nazwa',
    ] + $payload)->assertOk()->assertJsonPath('sceneLayoutSaved', false);
    expect($plan->refresh()->scene_layout)->toBe($stored)->and($plan->name)->toBe('Nowa nazwa');

    $this->postJson(route('creator.save-plan'), [
        'replace_plan_id' => $id, 'replace_plan_revision' => $renamed->json('planRevision'), 'items' => [],
    ] + $payload)->assertUnprocessable()->assertJsonValidationErrors('scene_layout');
    expect($plan->items()->value('quantity'))->toBe(2);
});

it('rejects a stale replacement after another session moves a rock', function () {
    enableCreatorScene();
    $this->freezeTime();
    $user = aquarist();
    $payload = creatorScenePayload();
    $saveUrl = route('creator.save-plan');
    $created = $this->actingAs($user)->postJson($saveUrl, $payload)->assertOk();
    $open = $created->json('creatorUrl');
    $first = $this->get($open)->assertOk()->viewData('config')['initialPlan'];
    $this->app['auth']->forgetGuards();
    $this->flushSession();
    $second = $this->actingAs($user)->get($open)->assertOk()->viewData('config')['initialPlan'];
    expect($first['revision'])->toBe($created->json('planRevision'))->toBe($second['revision']);

    $replacement = ['replace_plan_id' => $first['id'], 'replace_plan_revision' => $second['revision']];
    $moved = $payload;
    $moved['scene_layout']['objects'][0]['x'] = 0.3;
    $saved = $this->postJson($saveUrl, $replacement + $moved)->assertOk();
    expect($saved->json('planRevision'))->not->toBe($first['revision']);

    $this->postJson($saveUrl, $replacement + ['name' => 'Nazwa ze starszej sesji'] + $payload)
        ->assertConflict()->assertJsonPath('code', 'plan_conflict');
    $this->postJson($saveUrl, ['replace_plan_id' => $first['id']] + $payload)
        ->assertConflict()->assertJsonPath('code', 'plan_conflict');
    $current = $this->get($open)->assertOk()->viewData('config')['initialPlan'];
    expect($current['name'])->toBe($payload['name'])
        ->and($current['scene_layout'])->toEqual($moved['scene_layout'])
        ->and($current['revision'])->toBe($saved->json('planRevision'));
});

it('rejects invalid scene input without modifying the saved items or layout', function (string $path, mixed $value, string $error) {
    enableCreatorScene();
    $this->actingAs(aquarist());
    $payload = creatorScenePayload();
    $created = $this->postJson(route('creator.save-plan'), $payload)->assertOk();
    $id = $created->json('planId');
    $invalid = ['replace_plan_id' => $id, 'replace_plan_revision' => $created->json('planRevision'), 'name' => 'Nadpisanie'] + $payload;
    data_set($invalid, $path, $value);
    $this->postJson(route('creator.save-plan'), $invalid)->assertUnprocessable()->assertJsonValidationErrors($error);
    $plan = TankPlan::findOrFail($id);
    expect($plan->scene_layout)->toEqual($payload['scene_layout'])
        ->and($plan->name)->toBe($payload['name'])
        ->and($plan->items()->value('quantity'))->toBe(2);
})->with([
    'wersja' => ['scene_layout.version', 99, 'scene_layout'],
    'typ wersji' => ['scene_layout.version', '1', 'scene_layout'],
    'typ współrzędnej' => ['scene_layout.objects.0.x', '0.2', 'scene_layout.objects.0.x'],
    'obca ścieżka' => ['scene_layout.objects.0.url', '/creator/inna.webp', 'scene_layout.objects.0'],
    'duplikat' => ['scene_layout.objects.1.instanceId', 'skała-1', 'scene_layout.objects.1.instanceId'],
    'brak pozycji' => ['scene_layout.objects.0.catalogId', 'DK9999', 'scene_layout.objects.0'],
    'nadmiar sztuk' => ['items.0.qty', 1, 'scene_layout.objects'],
    'geometria i litraż' => ['liters', 111, 'scene_layout.tankGeometry'],
]);

it('checks round floor and protects future layouts even with the feature disabled', function () {
    enableCreatorScene();
    $this->actingAs(aquarist());
    $payload = creatorScenePayload();
    $payload['liters'] = 79;
    $payload['scene_layout']['tankGeometry'] = ['mode' => 'dimensions', 'shape' => 'cylinder', 'diameter' => 50, 'height' => 40, 'deduct' => null];
    $created = $this->postJson(route('creator.save-plan'), $payload)->assertOk();
    $id = $created->json('planId');
    $payload['scene_layout']['objects'][0]['x'] = 0;
    $payload['scene_layout']['objects'][0]['z'] = 0;
    $this->postJson(route('creator.save-plan'), ['replace_plan_id' => $id, 'replace_plan_revision' => $created->json('planRevision')] + $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('scene_layout.objects.0');

    $future = ['version' => 99, 'other' => ['dane']];
    $plan = TankPlan::findOrFail($id);
    $plan->update(['scene_layout' => $future]);
    $open = route('creator.show', ['plan' => $id]);
    $config = $this->get($open)->assertOk()->viewData('config');
    expect($config['initialPlan']['unsupportedLayout'])->toBeTrue()->and($config['initialPlan']['scene_layout'])->toBeNull();
    $this->travel(2)->seconds();
    shopSetting(SettingKey::CreatorExtended, false);
    $this->postJson(route('creator.save-plan'), ['replace_plan_id' => $id] + $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('scene_layout');
    expect($plan->refresh()->scene_layout)->toEqual($future);
});

it('rejects a JSON number that overflows to infinity', function () {
    enableCreatorScene();
    $raw = str_replace('"x":0.2', '"x":1e309', json_encode(creatorScenePayload(), JSON_THROW_ON_ERROR));
    $this->actingAs(aquarist())->call('POST', route('creator.save-plan'), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $raw)->assertUnprocessable()->assertJsonValidationErrors('scene_layout.objects.0.x');
});

it('persists validated backdrop and substrate in the current layout', function () {
    enableCreatorScene();
    $this->actingAs(aquarist());
    $payload = creatorScenePayload();
    $payload['scene_layout']['version'] = 2;
    $payload['scene_layout']['backdrop'] = ['kind' => 'navy', 'sides' => true];
    $payload['scene_layout']['ground'] = 'gravel';
    $created = $this->postJson(route('creator.save-plan'), $payload)->assertOk();
    $this->get($created->json('creatorUrl'))->assertOk()
        ->assertViewHas('config', fn (array $config): bool => $config['initialPlan']['scene_layout'] == $payload['scene_layout']);

    $payload['scene_layout']['backdrop'] = ['kind' => 'green', 'sides' => 1];
    $this->postJson(route('creator.save-plan'), $payload)->assertUnprocessable()
        ->assertJsonValidationErrors(['scene_layout.backdrop.kind', 'scene_layout.backdrop.sides']);
});
