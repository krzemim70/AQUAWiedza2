<?php

use App\Domain\Advisor\Engine\Option;
use App\Domain\Advisor\Engine\PhBand;
use App\Domain\Advisor\Engine\Question;
use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Advisor\Engine\TemperatureBand;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankType;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\Settings\SettingKey;
use App\Livewire\Aquarium\TankForm;
use Livewire\Livewire;

it('adds a tank in 3 fields with default name, redirects and shows next steps', function () {
    $user = aquarist();

    $this->actingAs($user)->get('/moje-akwarium')
        ->assertOk()
        ->assertSee('Dodaj pierwsze akwarium')
        ->assertSeeHtml('href="#add-heading"')
        ->assertSee('Więcej szczegółów (opcjonalnie)')
        ->assertDontSeeHtml('<details class="my-4 rounded-lg border border-line bg-tint px-4 py-2" open>');

    $component = Livewire::actingAs($user)->test(TankForm::class)
        ->assertSet('name', 'Moje akwarium')
        ->set('type', TankType::Planted->value)
        ->set('volume_liters', '120')
        ->call('save')
        ->assertHasNoErrors();

    $tank = Tank::ownedBy($user)->sole();
    expect($tank->name)->toBe('Moje akwarium')
        ->and($tank->type)->toBe(TankType::Planted)
        ->and($tank->volume_liters)->toBe(120)
        ->and($tank->size_band)->toBe(TankBand::Medium);

    $component->assertRedirect(route('aquarium.tank', $tank->id));

    $this->actingAs($user)->get(route('aquarium.tank', $tank->id))
        ->assertOk()
        ->assertSee('Zbiornik został dodany.')
        ->assertSee('Dodaj obsadę')
        ->assertSee('Zapisz pierwszy pomiar')
        ->assertSeeHtml(route('aquarium.tank', ['tank' => $tank->id, 'karta' => 'obsada']))
        ->assertSeeHtml(route('aquarium.tank', ['tank' => $tank->id, 'karta' => 'pomiary']))
        ->assertSee('(120&nbsp;l)', false);
});

it('derives size_band from volume_liters across all thresholds', function (int $liters, TankBand $expected) {
    $user = aquarist();

    Livewire::actingAs($user)->test(TankForm::class)
        ->set('name', 'Zbiornik '.$liters)
        ->set('type', TankType::General->value)
        ->set('volume_liters', (string) $liters)
        ->call('save')
        ->assertHasNoErrors();

    $tank = Tank::ownedBy($user)->sole();
    expect($tank->volume_liters)->toBe($liters)
        ->and($tank->size_band)->toBe($expected);
})->with([
    'nano 30l' => [30, TankBand::Nano],
    'small 40l' => [40, TankBand::Small],
    'small 100l' => [100, TankBand::Small],
    'medium 120l' => [120, TankBand::Medium],
    'large 300l' => [300, TankBand::Large],
    'huge 600l' => [600, TankBand::Huge],
]);

it('recalculates size_band when editing volume_liters and clears liters when switching to band', function () {
    $user = aquarist();

    Livewire::actingAs($user)->test(TankForm::class)
        ->set('type', TankType::General->value)
        ->set('volume_liters', '60')
        ->call('save')
        ->assertHasNoErrors();

    $tank = Tank::ownedBy($user)->sole();
    expect($tank->size_band)->toBe(TankBand::Small);

    Livewire::actingAs($user)->test(TankForm::class, ['tankId' => $tank->id])
        ->assertSet('volume_liters', '60')
        ->set('volume_liters', '300')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('saved', true)
        ->assertSet('size_band', TankBand::Large->value);

    expect($tank->fresh()->volume_liters)->toBe(300)
        ->and($tank->fresh()->size_band)->toBe(TankBand::Large);

    Livewire::actingAs($user)->test(TankForm::class, ['tankId' => $tank->id])
        ->set('volume_liters', '')
        ->set('size_band', TankBand::Nano->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($tank->fresh()->volume_liters)->toBeNull()
        ->and($tank->fresh()->size_band)->toBe(TankBand::Nano);
});

it('validates volume_liters against SettingKey::TankVolume bounds', function () {
    $user = aquarist();

    foreach (['0', '-5', '5001', 'abc'] as $bad) {
        Livewire::actingAs($user)->test(TankForm::class)
            ->set('type', TankType::General->value)
            ->set('volume_liters', $bad)
            ->call('save')
            ->assertHasErrors('volume_liters');
    }

    shopSetting(SettingKey::TankVolume, ['min' => 10, 'max' => 500]);

    foreach (['9', '501'] as $outOfRange) {
        Livewire::actingAs($user)->test(TankForm::class)
            ->set('type', TankType::General->value)
            ->set('volume_liters', $outOfRange)
            ->call('save')
            ->assertHasErrors('volume_liters');
    }

    Livewire::actingAs($user)->test(TankForm::class)
        ->set('type', TankType::General->value)
        ->set('volume_liters', '10')
        ->call('save')
        ->assertHasNoErrors();

    $tank = Tank::ownedBy($user)->sole();
    expect($tank->volume_liters)->toBe(10)->and($tank->size_band)->toBe(TankBand::Nano);
});

it('requires size_band when liters are omitted and saves when size_band is provided', function () {
    $user = aquarist();

    Livewire::actingAs($user)->test(TankForm::class)
        ->set('type', TankType::General->value)
        ->set('volume_liters', '')
        ->set('size_band', '')
        ->call('save')
        ->assertHasErrors('size_band')
        ->assertSeeHtml('<details class="my-4 rounded-lg border border-line bg-tint px-4 py-2" open>');

    Livewire::actingAs($user)->test(TankForm::class)
        ->set('type', TankType::General->value)
        ->set('volume_liters', '')
        ->set('size_band', TankBand::Large->value)
        ->call('save')
        ->assertHasNoErrors();

    $tank = Tank::ownedBy($user)->sole();
    expect($tank->volume_liters)->toBeNull()->and($tank->size_band)->toBe(TankBand::Large);
});

it('keeps tank limits unchanged when adding tanks in 3 fields', function () {
    $tankUser = aquarist();

    Livewire::actingAs($tankUser)->test(TankForm::class)
        ->set('type', TankType::General->value)
        ->set('volume_liters', '80')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::actingAs($tankUser)->test(TankForm::class)
        ->set('name', 'Drugi')
        ->set('type', TankType::Planted->value)
        ->set('volume_liters', '120')
        ->call('save')
        ->assertHasErrors('form');

    expect(Tank::ownedBy($tankUser)->count())->toBe(1);
    $this->actingAs($tankUser)->get('/moje-akwarium')->assertSee('możesz mieć maksymalnie 1 zbiornik');

    $fishroomUser = aquarist(true);
    foreach (['Pierwszy' => '60', 'Drugi' => '200'] as $name => $liters) {
        Livewire::actingAs($fishroomUser)->test(TankForm::class)
            ->set('name', $name)
            ->set('type', TankType::General->value)
            ->set('volume_liters', $liters)
            ->call('save')
            ->assertHasNoErrors();
    }

    expect(Tank::ownedBy($fishroomUser)->count())->toBe(2);
});

it('prefills the form from Guided Advisor results and from Drop results', function () {
    app(ImportPackage::class)->handle(kbPackage());
    $user = aquarist();

    $page = $this->actingAs($user)->get(route('advisor.guided'))->assertOk();
    foreach ([
        'Fauna',
        'Nano (< 40L)',
        'Ogólne / Towarzyskie',
        'Ryba',
        'Dopasuj do zbiornika (zalecane)',
        'Dolna',
        'Spokojny',
        'Grzałka sporadycznie (18-21,5)',
        'Woda kwaśna (poniżej 6.8)',
        'Ameryka Południowa',
    ] as $label) {
        $question = $page->viewData('step');
        expect($question)->toBeInstanceOf(Question::class);
        $option = array_find($question->options, fn (Option $item) => $item->label === $label);
        expect($option)->toBeInstanceOf(Option::class);

        $redirect = $this->post(route('advisor.guided.answer', $page->viewData('params')), [
            'key' => $question->key,
            'code' => $option->code,
        ])->assertStatus(303);
        $page = $this->get((string) $redirect->headers->get('Location'))->assertOk();
    }

    $saveUrl = (string) $page->viewData('saveTankUrl');
    $page->assertSee('Zapisz w moim akwarium')->assertSeeHtml('href="'.e($saveUrl).'"');
    expect($saveUrl)->toContain('#add-heading');

    $query = [];
    parse_str((string) parse_url($saveUrl, PHP_URL_QUERY), $query);

    $this->actingAs($user)->get($saveUrl)->assertOk()->assertSee('Dodaj zbiornik');

    Livewire::actingAs($user)->withQueryParams($query)->test(TankForm::class)
        ->assertSet('name', 'Moje akwarium')
        ->assertSet('type', TankType::General->value)
        ->assertSet('size_band', TankBand::Nano->value)
        ->assertSet('fish_size_band', '')
        ->assertSet('temp_band', TemperatureBand::Cool->value)
        ->assertSet('ph_band', PhBand::Acidic->value)
        ->call('save')
        ->assertHasNoErrors();

    $tank = Tank::ownedBy($user)->sole();
    expect($tank->type)->toBe(TankType::General)
        ->and($tank->size_band)->toBe(TankBand::Nano)
        ->and($tank->temp_band)->toBe(TemperatureBand::Cool)
        ->and($tank->ph_band)->toBe(PhBand::Acidic);

    Livewire::actingAs(aquarist())->withQueryParams([
        'typ' => 'Nieznany',
        'wielkosc' => 'bledne',
        'litry' => '999999',
        'ph' => 'zle',
    ])->test(TankForm::class)
        ->assertSet('type', '')
        ->assertSet('size_band', '')
        ->assertSet('volume_liters', '')
        ->assertSet('ph_band', '');

    auth()->logout();
    $drop = $this->post('/dobor', [
        'size' => 'nano',
        'fish' => 'huge',
        'temperature' => 'cold',
        'ph' => 'alkaline',
        'request_key' => 'quick-tank-prefill',
    ])->assertOk()->assertSee('Zapisz w moim akwarium');

    $dropUrl = (string) $drop->viewData('saveTankUrl');
    expect($dropUrl)->toContain('wielkosc=nano')->toContain('temperatura=cold')->toContain('ph=alkaline')->toContain('#add-heading');
});
