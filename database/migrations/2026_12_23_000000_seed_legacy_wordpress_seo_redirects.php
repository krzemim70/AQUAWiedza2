<?php

use App\Domain\Seo\Contracts\PublicSeo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const REASON = 'Migracja starych adresów WordPressa';

    /** @var array<string, string> */
    private const REDIRECTS = [
        '/wp-login.php' => '/logowanie',
        '/dashboard' => '/moje-akwarium',
        '/redfield' => '/moje-akwarium/redfield',
        '/regulamin-platformy-aikwarium' => '/regulamin',
        '/polityka-prywatnosci' => '/prywatnosc',
        '/polityka-plikow-cookies-eu' => '/prywatnosc',
        '/polityka-cookies' => '/prywatnosc',
        '/wp-sitemap.xml' => '/sitemap.xml',
        '/wp-sitemap-posts-page-1.xml' => '/sitemap.xml',
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::REDIRECTS as $source => $target) {
            if (DB::table('seo_redirects')->where('source_path', $source)->exists()) {
                continue;
            }

            DB::table('seo_redirects')->insert([
                'source_path' => $source,
                'target_path' => $target,
                'active' => true,
                'reason' => self::REASON,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        app(PublicSeo::class)->forgetRedirects();
    }

    public function down(): void
    {
        DB::table('seo_redirects')
            ->where('reason', self::REASON)
            ->whereIn('source_path', array_keys(self::REDIRECTS))
            ->delete();

        app(PublicSeo::class)->forgetRedirects();
    }
};
