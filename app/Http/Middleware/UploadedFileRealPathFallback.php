<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\File\UploadedFile as SymfonyUploadedFile;
use Symfony\Component\HttpFoundation\Response;

class UploadedFileRealPathFallback
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->path() !== 'livewire/upload-file') {
            return $next($request);
        }

        $request->files->replace($this->fallbackRealPaths($request->files->all()));

        return $next($request);
    }

    /**
     * @param  array<string, mixed>  $files
     * @return array<string, mixed>
     */
    private function fallbackRealPaths(array $files): array
    {
        foreach ($files as $key => $file) {
            if (is_array($file)) {
                $files[$key] = $this->fallbackRealPaths($file);

                continue;
            }

            if (! $file instanceof SymfonyUploadedFile) {
                continue;
            }

            $realPath = $file->getRealPath();

            if (is_string($realPath) && $realPath !== '') {
                continue;
            }

            $pathname = $file->getPathname();

            if ($pathname === '' || ! is_file($pathname) || ! is_readable($pathname)) {
                continue;
            }

            $files[$key] = new class($pathname, $file->getClientOriginalName(), $file->getClientMimeType(), $file->getError(), app()->runningUnitTests()) extends UploadedFile
            {
                public function getRealPath(): string|false
                {
                    $realPath = parent::getRealPath();

                    if (is_string($realPath) && $realPath !== '') {
                        return $realPath;
                    }

                    $pathname = $this->getPathname();

                    return $pathname !== '' && is_file($pathname) && is_readable($pathname)
                        ? $pathname
                        : false;
                }
            };
        }

        return $files;
    }
}
