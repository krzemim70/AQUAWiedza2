<?php

namespace App\Http\Controllers;

use App\Domain\Shops\Actions\ExportShopArchive;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopArchiveExport;
use App\Filament\Shop\Pages\ShopArchiveExportPage;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Zlecanie i autoryzowane pobieranie archiwum danych sklepu (ZIP) z dysku prywatnego przez podpisany link. */
class ShopArchiveController
{
    public function __construct(private ExportShopArchive $export) {}

    public function store(Request $request, Shop $shop): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $archive = $this->export->handle($actor, $shop);

        return redirect(ShopArchiveExportPage::getUrl(panel: 'shop', tenant: $shop))
            ->with('shop_archive_started', $archive->id);
    }

    public function download(Request $request, Shop $shop, ShopArchiveExport $archive): StreamedResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        abort_if($archive->shop_id !== $shop->id, 404);

        try {
            $download = $this->export->prepareDownload($actor, $shop, $archive, $request->ip());
        } catch (ValidationException $e) {
            $message = (string) collect($e->errors())->flatten()->first();
            abort(404, $message !== '' ? $message : 'Archiwum wygasło lub nie jest już dostępne.');
        }

        $stream = Storage::disk(ShopArchiveExport::DISK)->readStream($download->filePath);
        abort_if(! is_resource($stream), 404, 'Archiwum wygasło lub nie jest już dostępne.');

        return response()->streamDownload(static function () use ($stream): void {
            try {
                while (! feof($stream)) {
                    $chunk = fread($stream, 65536);
                    if ($chunk === false) {
                        break;
                    }
                    echo $chunk;
                }
            } finally {
                fclose($stream);
            }
        }, $download->downloadName, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
