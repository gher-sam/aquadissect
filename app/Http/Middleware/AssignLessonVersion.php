<?php

namespace App\Http\Middleware;

use App\Models\SpeciesPackage;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class AssignLessonVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        $package = $request->route('package');
        abort_unless($package instanceof SpeciesPackage, 404);

        // All three editors share one version sequence. Hold the lock through import.
        $lock = Cache::lock('lesson-revision:'.$package->species_id, 300);
        abort_unless($lock->get(), 409, 'Another version of this lesson is saving. Please retry in a moment.');
        try {
            // Older editor clients can still submit an explicit, validated version.
            if (! $request->has('version')) {
                $request->merge(['version' => $this->nextVersion($package)]);
            }

            return $next($request);
        } finally {
            $lock->release();
        }
    }

    private function nextVersion(SpeciesPackage $package): string
    {
        $versions = SpeciesPackage::where('species_id', $package->species_id)->pluck('version');
        // Deleted drafts keep a private recovery directory and cannot be reused.
        $root = storage_path('app/private/species-packages/'.$package->species->slug);
        if (File::isDirectory($root)) {
            foreach (File::directories($root) as $dir) {
                $versions->push(basename($dir));
            }
        }

        $highest = ['0', '0', '0'];
        $lastKey = '';
        foreach ($versions as $version) {
            $core = explode('-', $version, 2)[0];
            if (! preg_match('/^(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)$/D', $core)) {
                continue;
            }
            // Compare numeric components without narrowing long identifiers to PHP integers.
            $parts = explode('.', $core);
            $key = implode('.', array_map(fn ($n) => str_pad($n, 40, '0', STR_PAD_LEFT), $parts));
            if (strcmp($key, $lastKey) > 0) {
                $highest = $parts;
                $lastKey = $key;
            }
        }

        $highest[2] = str_increment($highest[2]);
        $version = implode('.', $highest);
        if (strlen($version) > 40) {
            throw ValidationException::withMessages(['version' => 'The next version exceeds the 40-character limit. Contact the administrator.']);
        }

        return $version;
    }
}
