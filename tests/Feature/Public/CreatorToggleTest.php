<?php

use App\Domain\Aquarium\Actions\CreatePlan;
use App\Domain\Aquarium\Data\PlanData;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Illuminate\Support\Facades\Storage;

it('enables creator route, navigation links, home CTA, advisor card, plan link and sitemap entry by default', function () {
    Storage::fake('local');
    app(ImportPackage::class)->handle(kbPackage());

    expect(app(Settings::class)->get(SettingKey::CreatorEnabled))->toBeTrue();

    $creatorUrl = route('creator.show');

    $this->get($creatorUrl)->assertOk();
    $this->get('/')->assertOk()->assertSeeHtml('href="'.$creatorUrl.'"');
    $this->get('/doradca')->assertOk()->assertSeeHtml('href="'.$creatorUrl.'"');
    $this->get('/sitemap-static.xml')->assertOk()->assertSee('<loc>'.$creatorUrl.'</loc>', false);

    $user = aquarist();
    $plan = app(CreatePlan::class)->handle($user, new PlanData('Plan domyślny', 'Ogólne / Towarzyskie', 'small'));

    $this->actingAs($user)->get('/')->assertOk()->assertSeeHtml('href="'.$creatorUrl.'"');
    $this->actingAs($user)->get('/doradca')->assertOk()->assertSeeHtml('href="'.$creatorUrl.'"');
    $this->actingAs($user)->get(route('plans.show', $plan->id))
        ->assertOk()
        ->assertSeeHtml('href="'.route('creator.show', ['plan' => $plan->id]).'"');
});

it('returns 404 for creator endpoints and hides creator links and sitemap entry when disabled', function () {
    Storage::fake('local');
    app(ImportPackage::class)->handle(kbPackage());

    $creatorUrl = route('creator.show');

    // Rozgrzanie cache mapy strony przy włączonym kreatorze.
    $this->get('/sitemap-static.xml')->assertOk()->assertSee($creatorUrl, false);

    shopSetting(SettingKey::CreatorEnabled, false);

    expect(app(Settings::class)->get(SettingKey::CreatorEnabled))->toBeFalse();

    $this->get($creatorUrl)->assertNotFound();
    $this->get(route('creator.cities'))->assertNotFound();
    $this->get(route('creator.auth'))->assertNotFound();
    $this->get(route('creator.bundle', ['version' => 'empty']))->assertNotFound();
    $this->post(route('creator.offers'), ['city' => 'Poznań', 'items' => []])->assertNotFound();

    $this->get('/')->assertOk()->assertDontSeeHtml($creatorUrl);
    $this->get('/doradca')->assertOk()->assertDontSeeHtml($creatorUrl);
    $this->get('/sitemap-static.xml')->assertOk()->assertDontSee($creatorUrl, false);

    $user = aquarist();
    $plan = app(CreatePlan::class)->handle($user, new PlanData('Plan wyłączony', 'Ogólne / Towarzyskie', 'small'));

    $this->actingAs($user)->get($creatorUrl)->assertNotFound();
    $this->actingAs($user)->post(route('creator.save-plan'), [])->assertNotFound();
    $this->actingAs($user)->get('/')->assertOk()->assertDontSeeHtml($creatorUrl);
    $this->actingAs($user)->get('/doradca')->assertOk()->assertDontSeeHtml($creatorUrl);
    $this->actingAs($user)->get(route('plans.show', $plan->id))
        ->assertOk()
        ->assertDontSeeHtml('Otwórz w kreatorze akwarium');
});
