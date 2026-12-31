<?php
namespace App\Services;
use Illuminate\Support\Facades\{Cache, DB};
use ZipArchive;
/**
 * Versions anyone may download, taken from the packages uploaded in the panel (Distribution).
 * Two locks keep private software private: the owner must open the product's downloads (panel or RUNIA_PUBLIC_DOWNLOADS)
 * and the file must be an installable app. A source ZIP is never offered.
 */
final class AppReleases
{
    public const TYPES = ['android' => ['apk', 'application/vnd.android.package-archive'], 'windows' => ['zip', 'application/zip']];

    /** Newest first. */
    public function all(string $product, int $limit = 30): array
    {
        if (!in_array($product, config('runia.public_downloads', []), true) && !DB::table('catalog.products')->where('code', $product)->value('public_downloads')) return [];
        $rows = DB::table('distribution.artifacts as a')->join('distribution.releases as r', 'r.id', '=', 'a.release_id')->join('catalog.products as p', 'p.id', '=', 'r.product_id')
            ->where('p.code', $product)->where('p.status', 'active')->whereNull('a.withdrawn_at')->orderByDesc('a.created_at')->orderBy('r.id')->limit($limit)
            ->get(['r.id', 'r.version', 'r.notes', 'a.sha256', 'a.size_bytes', 'a.created_at', 'p.name']);
        $list = [];
        foreach ($rows as $row) {
            $path = PrivateBundle::path($row->id);
            // Without a volume Railway loses the file on every deploy: do not promise it.
            if (!is_file($path) || is_link($path) || filesize($path) !== (int) $row->size_bytes) continue;
            if (!$platform = $this->platform($path, $row->sha256)) continue;
            $row->path = $path;
            $row->platform = $platform;
            // «1.45.2-windows» is how the panel keeps two files of one version apart.
            $row->version = preg_replace('/[-_ ]?(windows|android)$/i', '', $row->version);
            $list[] = $row;
        }
        return $list;
    }

    public function latest(string $product, string $platform): ?object
    {
        foreach ($this->all($product) as $row) if ($row->platform === $platform) return $row;
        return null;
    }

    private function platform(string $path, string $sha): ?string
    {
        return Cache::rememberForever('app-release:'.$sha, function () use ($path): string {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::RDONLY) !== true) return '';
            try {
                if ($zip->locateName('AndroidManifest.xml') !== false && $zip->locateName('classes.dex') !== false) return 'android';
                // The program sits at the top or inside one folder.
                for ($i = 0; $i < $zip->numFiles; $i++) if (preg_match('#^([^/]+/)?[^/]+\.exe$#i', (string) $zip->getNameIndex($i))) return 'windows';
                return '';
            } finally { $zip->close(); }
        }) ?: null;
    }
}
