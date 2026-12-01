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
    $id = $this->actingAs($user)->postJson(route('creator.save-plan'), $payload)->assertOk()->json('planId');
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
    $id = $this->postJson(route('creator.save-plan'), $payload)->assertOk()->json('planId');
    $plan = TankPlan::findOrFail($id);
    $open = route('creator.show', ['plan' => $id]);
    $config = $this->get($open)->assertOk()->assertDontSee('Położenie wybranej sztuki')->viewData('config');
    expect($plan->scene_layout)->toBeNull()->and($config['stage3d'])->toBeFalse()->and($config['extended'])->toBeTrue();

    shopSetting(SettingKey::CreatorStage3d, true);
    $this->postJson(route('creator.save-plan'), ['replace_plan_id' => $id] + $payload)->assertOk();
    $stored = $plan->refresh()->scene_layout;
    $this->travel(2)->seconds();
    shopSetting(SettingKey::CreatorExtended, false);

    $config = $this->get($open)->assertOk()->assertDontSee('Położenie wybranej sztuki')->viewData('config');
    expect($config['initialPlan']['scene_layout'])->toBeNull()
        ->and($config['initialPlan']['items'])->toBe($payload['items']);
    $this->postJson(route('creator.save-plan'), [
        'replace_plan_id' => $id, 'name' => 'Nowa nazwa', 'scene_layout' => [],
    ] + $payload)->assertOk();
    expect($plan->refresh()->scene_layout)->toBe($stored)->and($plan->name)->toBe('Nowa nazwa');

    $this->postJson(route('creator.save-plan'), [
        'replace_plan_id' => $id, 'items' => [],
    ] + $payload)->assertUnprocessable()->assertJsonValidationErrors('scene_layout');
    expect($plan->items()->value('quantity'))->toBe(2);
});

it('rejects invalid scene input without modifying the saved items or layout', function (string $path, mixed $value, string $error) {
    enableCreatorScene();
    $this->actingAs(aquarist());
    $payload = creatorScenePayload();
    $id = $this->postJson(route('creator.save-plan'), $payload)->assertOk()->json('planId');
    $invalid = ['replace_plan_id' => $id, 'name' => 'Nadpisanie'] + $payload;
    data_set($invalid, $path, $value);
    $this->postJson(route('creator.save-plan'), $invalid)->assertUnprocessable()->assertJsonValidationErrors($error);
    $plan = TankPlan::findOrFail($id);
    expect($plan->scene_layout)->toEqual($payload['scene_layout'])
        ->and($plan->name)->toBe($payload['name'])
        ->and($plan->items()->value('quantity'))->toBe(2);
})->with([
    'wersja' => ['scene_layout.version', 2, 'scene_layout'],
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
    $id = $this->postJson(route('creator.save-plan'), $payload)->assertOk()->json('planId');
    $payload['scene_layout']['objects'][0]['x'] = 0;
    $payload['scene_layout']['objects'][0]['z'] = 0;
    $this->postJson(route('creator.save-plan'), ['replace_plan_id' => $id] + $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('scene_layout.objects.0');

    $future = ['version' => 2, 'other' => ['dane']];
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
