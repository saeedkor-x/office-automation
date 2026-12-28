<?php

declare(strict_types=1);

namespace App\Services\Tickets;

use App\Jobs\DeletePrivateFiles;
use App\Models\TicketFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use RuntimeException;

final class PrivateFiles
{
    public function attach(Model $parent, array $uploads, array &$paths): void
    {
        foreach ($uploads as $upload) {
            $name = (string) Str::uuid();
            $path = 'ticket-files/'.$name;
            $paths[] = $path;
            if (! $upload->isValid() || $upload->storeAs('ticket-files', $name, 'local') !== $path) {
                throw new RuntimeException('Private upload failed.');
            }
            $file = new TicketFile;
            $file->forceFill(['disk' => 'local', 'path' => $path, 'original_name' => basename(str_replace('\\', '/', $upload->getClientOriginalName())),
                'mime_type' => $upload->getMimeType(), 'size_bytes' => $upload->getSize(), 'created_at' => now('UTC')]);
            $parent->files()->save($file);
        }
    }

    public function discard(array $paths): void
    {
        DeletePrivateFiles::attempt($paths);
    }
}
