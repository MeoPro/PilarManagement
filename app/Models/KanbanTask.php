<?php

namespace App\Models;

use Database\Factories\KanbanTaskFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class KanbanTask extends Model
{
    public const STATUSES = [
        'plan' => 'Plan',
        'proses' => 'Proses',
        'selesai' => 'Selesai',
        'batal' => 'Batal',
    ];

    /** @use HasFactory<KanbanTaskFactory> */
    use HasFactory;

    protected $fillable = [
        'assignee_id',
        'created_by_id',
        'task_date',
        'read_at',
        'title',
        'description',
        'status',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'assignee_id' => 'integer',
            'created_by_id' => 'integer',
            'task_date' => 'date',
            'position' => 'integer',
            'read_at' => 'datetime',
        ];
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function statusChanges(): HasMany
    {
        return $this->hasMany(KanbanTaskStatusChange::class)
            ->orderBy('changed_at')
            ->orderBy('id');
    }

    public function getBoardStatusAttribute(): string
    {
        return $this->status === 'belum_selesai' ? 'proses' : $this->status;
    }

    public function getStatusLabelAttribute(): string
    {
        return self::labelForStatus($this->status);
    }

    public static function labelForStatus(string $status): string
    {
        return $status === 'belum_selesai'
            ? self::STATUSES['proses']
            : (self::STATUSES[$status] ?? $status);
    }

    public function isReopened(): bool
    {
        $statusChanges = $this->statusChanges;
        $latestStatusChange = $statusChanges->last();
        $latestCompletion = $statusChanges->where('to_status', 'selesai')->last();
        $reopenChange = $latestCompletion === null
            ? null
            : $statusChanges->first(fn (KanbanTaskStatusChange $statusChange): bool => $statusChange->id > $latestCompletion->id
                && filled($statusChange->reason));

        return $this->status !== 'selesai'
            && $reopenChange !== null
            && $latestStatusChange !== null;
    }
}
