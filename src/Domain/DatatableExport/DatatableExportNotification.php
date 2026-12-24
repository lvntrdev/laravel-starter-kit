<?php

namespace Lvntr\StarterKit\Domain\DatatableExport;

use Illuminate\Notifications\Notification;

/**
 * Tells the user that a queued export is ready, or that it failed.
 *
 * Deliberately not registered with NotificationTypes: the bell is the only way
 * to the file, so it must not be possible to switch it off.
 */
class DatatableExportNotification extends Notification
{
    private function __construct(
        private readonly ?string $key = null,
        private readonly ?string $uuid = null,
        private readonly int $rows = 0,
    ) {}

    public static function ready(string $key, string $uuid, int $rows): self
    {
        return new self($key, $uuid, $rows);
    }

    public static function failed(): self
    {
        return new self;
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return in_array(config('broadcasting.default'), [null, 'null', 'log'], true)
            ? ['database']
            : ['database', 'broadcast'];
    }

    /**
     * @return array{title: string, body: string, icon: string, severity: string, url?: string, download?: true}
     */
    public function toArray(object $notifiable): array
    {
        if ($this->uuid === null) {
            return [
                'title' => __('sk-datatable.export_failed_title'),
                'body' => __('sk-datatable.export_failed_body'),
                'icon' => 'pi pi-times-circle',
                'severity' => 'danger',
            ];
        }

        return [
            'title' => __('sk-datatable.export_ready_title'),
            'body' => __('sk-datatable.export_ready_body', [
                'rows' => $this->rows,
                'hours' => DatatableExportStore::retentionHours(),
            ]),
            'icon' => 'pi pi-download',
            'severity' => 'success',
            // Root-relative: a worker with a wrong APP_URL cannot break the link.
            'url' => route('datatable-exports.download', ['key' => $this->key, 'id' => $this->uuid], absolute: false),
            'download' => true,
        ];
    }
}
