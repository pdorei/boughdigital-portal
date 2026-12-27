<?php

namespace App\Models;

use App\Enums\ClientStatus;
use App\Enums\DocumentFolder;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['workspace_id', 'name', 'slug', 'website_url', 'status', 'metadata', 'country', 'industry', 'sales_type_id', 'start_date', 'ended_at', 'team_leader_id', 'lead_writer_id', 'delivery_method', 'monthly_word_allowance', 'show_writer_names', 'other_domains', 'registration_number', 'phone', 'address', 'mailing_address', 'background', 'allow_uploads', 'folders', 'created_by'])]
class Client extends Model
{
    use HasFactory;

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function teamLeader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'team_leader_id');
    }

    public function leadWriter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lead_writer_id');
    }

    public function salesType(): BelongsTo
    {
        return $this->belongsTo(SalesType::class);
    }

    public function commercial(): HasOne
    {
        return $this->hasOne(ClientCommercial::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(ClientContact::class);
    }

    public function accessDetails(): HasMany
    {
        return $this->hasMany(ClientAccessDetail::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function trackedKeywords(): HasMany
    {
        return $this->hasMany(TrackedKeyword::class);
    }

    public function metrics(): HasMany
    {
        return $this->hasMany(ClientMetric::class);
    }

    public function surveys(): HasMany
    {
        return $this->hasMany(Survey::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ClientReview::class);
    }

    /** @return list<DocumentFolder> the folders this client uses; every folder until somebody chose */
    public function documentFolders(): array
    {
        return array_values(array_filter(DocumentFolder::cases(), fn (DocumentFolder $folder) => ! $this->folders || in_array($folder->value, $this->folders, true) || $folder->isFixed()));
    }

    /** The first of these folders this client uses, or Other. For documents the portal files by itself. */
    public function folderOr(string ...$folders): DocumentFolder
    {
        return collect($folders)->map(DocumentFolder::from(...))->first(fn (DocumentFolder $folder) => in_array($folder, $this->documentFolders(), true), DocumentFolder::Other);
    }

    /** An active client counts as new for its first 60 days. This is never stored. */
    public function isNew(): bool
    {
        return $this->status === ClientStatus::Active && $this->start_date !== null && $this->start_date->isAfter(now()->subDays(60));
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ClientDocument::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function competitors(): HasMany
    {
        return $this->hasMany(ClientCompetitor::class);
    }

    public function integrations(): HasMany
    {
        return $this->hasMany(ClientIntegration::class);
    }

    public function contentPillars(): HasMany
    {
        return $this->hasMany(ContentPillar::class);
    }

    public function calendarEntries(): HasMany
    {
        return $this->hasMany(ContentCalendarEntry::class);
    }

    public function articles(): HasMany
    {
        return $this->hasMany(Article::class);
    }

    public function aiConfig(): HasOne
    {
        return $this->hasOne(ClientAiConfig::class);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_client_access')->withTimestamps();
    }

    /**
     * Admins see every client in the workspace; everyone else only the
     * clients they were explicitly given access to.
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user, Workspace $workspace): void
    {
        $query->whereBelongsTo($workspace);
        $role = $user->roleInWorkspace($workspace);
        if (! $user->hasPermission('workspace.clients.view', $workspace)) {
            $query->whereRaw('1=0');

            return;
        }
        if ($role->canAccessAllWorkspaceClients()) {
            return;
        }

        $query->whereIn('clients.id', $user->grantedClients($workspace->id)->select('clients.id'));
    }

    protected function casts(): array
    {
        return [
            'status' => ClientStatus::class,
            'metadata' => 'array',
            'start_date' => 'date',
            'ended_at' => 'date',
            'show_writer_names' => 'boolean',
            'other_domains' => 'array',
            'background' => 'array',
            'allow_uploads' => 'boolean',
            'folders' => 'array',
        ];
    }
}
