<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\Service;
use App\Support\AnnouncementContentSanitizer;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;

final class AnnouncementService
{
    // This existing row identifies the board even before its first announcement.
    public const MIGRATION = '2026_11_01_103218_create_announcements_table';

    public function listing(array $filters): Collection
    {
        $query = Announcement::query();
        $items = ($filters['sort'] ?? 'board') === 'published_desc'
            ? $query->latest()->orderByDesc('id')->get()
            : $query->orderBy('sort_order')->orderBy('id')->get();
        $needle = trim($filters['q'] ?? '');
        if ($needle === '') {
            return $items;
        }

        $content = app(AnnouncementContentSanitizer::class);

        return $items->filter(fn ($item) => mb_stripos($item->title, $needle) !== false
            || mb_stripos($content->visibleText($content->clean($item->content)), $needle) !== false)->values();
    }

    public function save(array $data, ?string $id = null): Announcement
    {
        return $this->write(function (Collection $items) use ($data, $id) {
            $isNew = $id === null;
            $item = $isNew ? new Announcement : $items->findOrFail($id);
            $limit = config('announcements.max_count');
            if ($isNew && $items->count() >= $limit) {
                $this->conflict('ANNOUNCEMENT_LIMIT_REACHED', 'تابلو به سقف تعداد اطلاعیه رسیده است.', $limit);
            }
            $move = $isNew || ($data['move_to_top'] ?? false);
            unset($data['move_to_top']);
            if (isset($data['service_id']) && (int) $data['service_id'] !== $item->service_id
                && ! Service::query()->whereKey($data['service_id'])->sharedLock()->first(['id'])) {
                throw ValidationException::withMessages(['service_id' => 'خدمت انتخاب‌شده موجود نیست یا آرشیو شده است.']);
            }
            $item->fill($data);
            if ($isNew) {
                $item->sort_order = 1;
            }
            $item->save();
            if ($move) {
                $items = $items->reject(fn ($other) => $other->is($item))->prepend($item);
            }
            $this->positions($items);

            return $item;
        });
    }

    public function delete(string $id): void
    {
        $this->write(function (Collection $items) use ($id) {
            $item = $items->findOrFail($id);
            $limit = config('announcements.min_count');
            if ($items->count() <= $limit) {
                $this->conflict('ANNOUNCEMENT_MIN_REQUIRED', 'حداقل تعداد اطلاعیه باید حفظ شود.', $limit);
            }
            $item->delete();
            $this->positions($items->reject(fn ($other) => $other->is($item)));
        });
    }

    public function reorder(array $ids): Collection
    {
        return $this->write(function (Collection $items) use ($ids) {
            $byId = $items->keyBy('id');
            if (count($ids) !== $byId->count() || array_diff($ids, $items->modelKeys())) {
                $this->conflict('ANNOUNCEMENT_ORDER_CONFLICT', 'فهرست شناسه‌ها با تابلوی فعلی سازگار نیست.');
            }
            $ordered = new Collection(array_map(fn ($id) => $byId->get($id), $ids));
            $this->positions($ordered);

            return $ordered;
        });
    }

    private function positions(Collection $items): void
    {
        foreach ($items->values() as $index => $item) {
            if ($item->sort_order !== $index + 1) {
                $item->update(['sort_order' => $index + 1]);
            }
        }
    }

    private function write(Closure $operation): mixed
    {
        $db = DB::connection();
        $sqlite = $db->getDriverName() === 'sqlite';
        $previousTimeout = null;
        try {
            if ($sqlite) {
                $previousTimeout = (int) $db->selectOne('PRAGMA busy_timeout', [], false)->timeout;
                $db->statement('PRAGMA busy_timeout = 5000');
            }

            return $db->transaction(function () use ($db, $sqlite, $operation) {
                if ($sqlite) {
                    // Acquire the SQLite writer reservation before reading, including inside a savepoint.
                    $db->update('UPDATE announcements SET sort_order = sort_order WHERE 0');
                } else {
                    $table = config('database.migrations.table');
                    $prefix = $db->getTablePrefix();
                    // An old installation can have a nontransactional migration ledger.
                    $storage = $db->selectOne(
                        "SELECT COUNT(*) AS transactional_tables FROM information_schema.tables
                         WHERE table_schema = DATABASE() AND table_name IN (?, ?) AND engine = 'InnoDB'",
                        [$prefix.$table, $prefix.'announcements'], false
                    );
                    abort_unless((int) $storage->transactional_tables === 2, 503, 'ذخیره‌سازی تراکنشی تابلو در دسترس نیست.');
                    $ledger = $db->table($table)->useWritePdo();
                    $id = (clone $ledger)->where('migration', self::MIGRATION)->value('id');
                    // Lock by primary key; InnoDB releases it at the outermost transaction boundary.
                    $lock = $db->isMaria() ? 'for update wait 5' : 'for update nowait';
                    abort_unless($id && $ledger->where('id', $id)->where('migration', self::MIGRATION)->lock($lock)->first(),
                        503, 'قفل تراکنشی تابلو در دسترس نیست.');
                }
                $items = Announcement::query()->useWritePdo()->orderBy('sort_order')->orderBy('id')->lockForUpdate()->get();

                return $operation($items);
            });
        } catch (PDOException $exception) {
            // Laravel wraps lock errors inside nested transactions.
            $cause = $exception instanceof DeadlockException ? $exception->getPrevious() : $exception;
            $driverCode = $cause instanceof PDOException ? (int) ($cause->errorInfo[1] ?? 0) : 0;
            if (in_array($driverCode, $sqlite ? [5, 6, 517] : [1205, 1213, 3572], true)) {
                $this->conflict('ANNOUNCEMENT_BUSY', 'تابلو در حال تغییر است. دوباره تلاش کنید.');
            }
            throw $exception;
        } finally {
            if ($previousTimeout !== null) {
                $db->statement('PRAGMA busy_timeout = '.$previousTimeout);
            }
        }
    }

    private function conflict(string $code, string $message, ?int $limit = null): never
    {
        throw new HttpResponseException(response()->json(array_filter(compact('code', 'message', 'limit'), fn ($v) => $v !== null), 409));
    }
}
