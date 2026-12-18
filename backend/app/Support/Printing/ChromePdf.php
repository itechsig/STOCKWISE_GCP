<?php

namespace App\Support\Printing;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * An HTML page printed to PDF by the server's own Google Chrome / Chromium (headless), as the browser would print
 * it: its own @page size, no header / footer. Shared by the Kartu Stok and the print designs.
 */
final class ChromePdf
{
    public static function render(string $html): string
    {
        File::ensureDirectoryExists(storage_path('app/tmp-pdf'));
        // the configured browser, else Chrome / Chromium where Linux servers (Google Cloud) put them
        $chrome = collect([config('stockwise.chrome_path'), '/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/google-chrome', '/usr/bin/google-chrome-stable',
            // a Windows PC without Chrome: Microsoft Edge prints the same way
            'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', 'C:/Program Files/Microsoft/Edge/Application/msedge.exe'])
            ->first(fn ($p) => $p && is_file($p));
        if (! $chrome) {
            throw new RuntimeException('Google Chrome / Chromium tidak ditemukan di server (STOCKWISE_CHROME_PATH) — PDF tidak bisa dibuat.');
        }
        // folders an earlier run could not remove (Chrome still held its profile)
        foreach (File::directories(storage_path('app/tmp-pdf')) as $old) {
            if (filemtime($old) < time() - 3600) {
                try {
                    File::deleteDirectory($old);
                } catch (\Throwable) {
                }
            }
        }
        $dir = storage_path('app/tmp-pdf/'.Str::uuid());
        File::ensureDirectoryExists($dir);
        try {
            file_put_contents("$dir/doc.html", $html);
            $process = new Process([
                // --headless (not =new): on this server only this mode writes the PDF
                // --disable-dev-shm-usage: on a Linux server /dev/shm is small and Chrome crashed without it
                $chrome, '--headless', '--disable-gpu', '--no-sandbox', '--disable-dev-shm-usage', '--no-first-run', '--no-pdf-header-footer',
                '--user-data-dir='.$dir.'/profile', '--print-to-pdf='.$dir.'/doc.pdf', 'file://'.(str_starts_with($dir, '/') ? '' : '/').str_replace('\\', '/', $dir).'/doc.html', // file:///C:/… on Windows, file:///var/… on Linux
            ]);
            // a writable home for Chrome (the web server's own, e.g. /var/www, is not): it crashes without one
            $process->setEnv(['HOME' => $dir])->setTimeout(60)->run();
            // Chrome may finish writing just after its launcher returned
            for ($i = 0; $i < 60 && (! is_file("$dir/doc.pdf") || filesize("$dir/doc.pdf") === 0); $i++) {
                usleep(500_000);
                clearstatcache();
            }
            if (! is_file("$dir/doc.pdf") || filesize("$dir/doc.pdf") === 0) {
                throw new RuntimeException('PDF gagal dibuat: '.trim($process->getErrorOutput() ?: $process->getOutput()));
            }

            usleep(300_000); // let Chrome release the file

            return (string) file_get_contents("$dir/doc.pdf");
        } finally {
            // the Chrome profile can stay locked a moment — never fail the download on cleanup
            try {
                File::deleteDirectory($dir);
            } catch (\Throwable) {
            }
        }
    }
}
