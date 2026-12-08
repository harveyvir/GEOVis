<?php

namespace Tests\Feature\GeoVis\Locale;

use App\Models\Brand;
use App\Models\User;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocaleSelectionTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();

        $this->actingAs(User::factory()->create());
    }

    public function test_default_interface_language_is_english_and_switcher_is_in_navigation(): void
    {
        $response = $this->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('<html lang="en">', false);
        $response->assertSee('Interface language');
        $response->assertSee('EN');
        $response->assertSee('中文');
        $response->assertSee('Dashboard');
    }

    public function test_navigation_order_is_dashboard_onboard_accounts_then_brand_panels(): void
    {
        $content = $this->get(route('dashboard'))->assertOk()->getContent();

        $positions = [];
        foreach ([
            route('onboarding.create'),
            route('dashboard.accounts'),
            route('dashboard.answers', ['brand' => $this->brand->id]),
            route('dashboard.sources', ['brand' => $this->brand->id]),
            route('dashboard.gaps', ['brand' => $this->brand->id]),
            route('dashboard.competitors', ['brand' => $this->brand->id]),
            route('dashboard.prompts', ['brand' => $this->brand->id]),
            route('dashboard.reports', ['brand' => $this->brand->id]),
        ] as $url) {
            $positions[] = strpos($content, $url);
        }

        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
    }

    public function test_switching_to_chinese_sets_session_and_cookie_and_renders_chinese(): void
    {
        $response = $this
            ->from(route('dashboard'))
            ->post(route('locale.update'), ['locale' => 'zh_CN']);

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('locale', 'zh_CN');
        $response->assertCookie('locale', 'zh_CN');

        $page = $this->get(route('dashboard'));

        $page->assertOk();
        $page->assertSee('<html lang="zh-CN">', false);
        $page->assertSee('界面语言');
        $page->assertSee('仪表盘');
        $page->assertSee('aria-current="true"', false);
    }

    public function test_cookie_locale_renders_chinese_without_a_session_locale(): void
    {
        $response = $this
            ->withCookie('locale', 'zh_CN')
            ->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('<html lang="zh-CN">', false);
        $response->assertSee('仪表盘');
    }

    public function test_invalid_locale_is_rejected_and_ignored(): void
    {
        $response = $this
            ->from(route('dashboard'))
            ->post(route('locale.update'), ['locale' => 'fr']);

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHasErrors('locale');
        $response->assertSessionMissing('locale');

        $this->withCookie('locale', 'fr')
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('<html lang="en">', false)
            ->assertSee('Dashboard');
    }

    public function test_validation_message_renders_in_chinese(): void
    {
        $response = $this
            ->withSession(['locale' => 'zh_CN'])
            ->from(route('dashboard.prompts', ['brand' => $this->brand->id]))
            ->post(route('dashboard.prompts.store', ['brand' => $this->brand->id]), [
                'text' => '',
            ]);

        $response->assertSessionHasErrors([
            'text' => '提示词文本为必填项。',
        ]);
    }

    public function test_guest_pages_have_switcher_and_can_switch_to_chinese(): void
    {
        auth()->logout();

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Interface language')
            ->assertSee('EN')
            ->assertSee('中文');

        $this->from(route('login'))
            ->post(route('locale.update'), ['locale' => 'zh_CN'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('locale', 'zh_CN')
            ->assertCookie('locale', 'zh_CN');

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('<html lang="zh-CN">', false)
            ->assertSee('界面语言')
            ->assertSee('登录');
    }
}
