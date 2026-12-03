<?php

namespace App\Services\SharePoint;

use App\Models\Document;
use App\Models\DocumentType;
use RuntimeException;
use Throwable;
use Unico\Core\Enums\DocumentStatus;

class DocumentImporter
{
    private const MAX_URL_LENGTH = 255;

    public function __construct(
        private readonly SharePointClient $client,
        private readonly FornitoreMatcher $matcher,
        private readonly EmployeeMatcher $employeeMatcher,
        private readonly DocumentClassifier $classifier,
        private readonly DocumentVersioner $versioner,
    ) {}

    /** @return list<array<string, mixed>> */
    public function run(string $rootName, bool $commit, string $subjectType = 'fornitore'): array
    {
        $root = $this->client->findChildFolder('root', $rootName)
            ?? throw new RuntimeException("Cartella radice non trovata: {$rootName}");

        $rows = [];
        $matches = [];
        $touched = [];

        foreach ($this->client->files($root['id']) as $file) {
            $segments = explode('/', $file->path);

            if (count($segments) < 2) {
                $rows[] = $this->row($file, null, null, 'none', null, 'skipped_outside_collaborator');

                continue;
            }

            $collaborator = $segments[0];
            $match = $matches[$collaborator] ??= $this->matchSubject($collaborator, $subjectType);

            if ($match->subject === null) {
                $rows[] = $this->row($file, $collaborator, null, 'none', null, 'skipped_no_fornitore');

                continue;
            }

            // File già importato, con tipo e data, e non modificato su SharePoint (stesso etag): niente nuova classificazione AI,
            // che a ogni riscansione costava una chiamata per file già noto.
            if ($this->isUnchanged($file)) {
                $rows[] = $this->row($file, $collaborator, $match, $match->kind, null, 'exists');

                continue;
            }

            // File non noto per ID SharePoint ma già presente per lo stesso soggetto con lo stesso nome (importato in altro modo): non si duplica.
            if ($this->existsByName($file, $match)) {
                $rows[] = $this->row($file, $collaborator, $match, $match->kind, null, 'exists_by_name');

                continue;
            }

            foreach ($this->classifier->classify($file->path) as $classification) {
                $error = null;
                try {
                    $action = $commit ? $this->store($file, $match, $classification) : 'dry_run';
                } catch (Throwable $e) {
                    $action = 'error';
                    $error = $e->getMessage();
                }
                if ($commit && $error === null && $classification->documentTypeId !== null) {
                    $touched[$match->documentableType.'|'.$match->subject->id.'|'.$classification->documentTypeId] = [$match->documentableType, (string) $match->subject->id, $classification->documentTypeId];
                }
                $rows[] = $this->row($file, $collaborator, $match, $match->kind, $classification, $action, $error);
            }
        }

        foreach ($touched as [$documentableType, $documentableId, $documentTypeId]) {
            $this->versioner->supersedeOlderVersions($documentableType, $documentableId, $documentTypeId);
        }

        return $rows;
    }

    /** Il file è già in documents con tipo e data di emissione, nessun record senza tipo, e l'etag coincide: nulla da riclassificare. */
    private function isUnchanged(SharePointFile $file): bool
    {
        if ($file->etag === null) {
            return false;
        }

        $docs = Document::withTrashed()
            ->where('source_app', 'sharepoint')
            ->where('app_id', $file->id)
            ->get(['document_type_id', 'app_etag', 'emitted_at']);

        return $docs->isNotEmpty()
            && $docs->every(fn (Document $d): bool => $d->document_type_id !== null
                && $d->emitted_at !== null
                && $d->app_etag === $file->etag
                // Stessa data di modifica del file: se SharePoint l'ha cambiata, il file va riletto.
                && ($file->modifiedAt === null || $d->emitted_at->toDateString() === $file->modifiedAt->toDateString()));
    }

    /** Stesso soggetto e stesso nome file di un documento già classificato (anche eliminato): il file è già noto, qualunque sia l'ID SharePoint. */
    private function existsByName(SharePointFile $file, SubjectMatch $match): bool
    {
        return Document::withTrashed()
            ->where('documentable_type', $match->documentableType)
            ->where('documentable_id', $match->subject->id)
            ->where('name', $file->name)
            ->whereNotNull('document_type_id')
            ->exists();
    }

    private function store(SharePointFile $file, SubjectMatch $match, Classification $c): string
    {
        // Senza tipo dedotto il file è già importato se esiste a qualsiasi tipo (anche assegnato dopo): non va duplicato.
        $existing = Document::withTrashed()
            ->where('source_app', 'sharepoint')
            ->where('app_id', $file->id)
            ->when(
                $c->documentTypeId !== null,
                fn ($q) => $q->where('document_type_id', $c->documentTypeId)
            )
            ->first();

        if ($existing !== null) {
            // Backfill delle date solo per i record importati prima che venissero gestite.
            if ($existing->emitted_at === null && $existing->expires_at === null && $file->modifiedAt !== null) {
                $existing->update(['emitted_at' => $file->modifiedAt]);

                return 'backfilled';
            }

            return 'exists';
        }

        $attributes = $this->attributes($file, $match, $c);

        // Attestato già registrato dalla segreteria ma ancora solo sul suo PC (record locale): il file trovato ora su SharePoint
        // si abbina a quel record, non ne crea un secondo.
        $local = $this->localRecordFor($match, $c);

        if ($local !== null) {
            $local->update([
                'source_app' => 'sharepoint',
                'sync_status' => 'synced',
                'app_id' => $file->id,
                'app_drive_id' => $attributes['app_drive_id'],
                'app_etag' => $file->etag,
                'document_url' => $attributes['document_url'] ?? $local->document_url,
                'emitted_at' => $local->emitted_at ?? $file->modifiedAt,
                'metadata' => array_merge((array) $local->metadata, array_diff_key($attributes['metadata'], ['needs_review' => 1]), ['linked_from_local' => true]),
            ]);

            return 'linked';
        }

        // Un record importato in precedenza senza tipo viene ricollegato, non duplicato.
        if ($c->documentTypeId !== null) {
            $untyped = Document::where('source_app', 'sharepoint')
                ->where('app_id', $file->id)
                ->whereNull('document_type_id')
                ->first();

            if ($untyped !== null) {
                $untyped->update($attributes);

                return 'updated';
            }
        }

        Document::create($attributes);

        return 'created';
    }

    /**
     * Record locale (documento arrivato, file non ancora su SharePoint) dello stesso soggetto e tipo, solo per i tipi in
     * `sharepoint_import.link_local_types`. Con più candidati si abbina il più vecchio.
     */
    private function localRecordFor(SubjectMatch $match, Classification $c): ?Document
    {
        if ($c->documentTypeId === null) {
            return null;
        }

        $types = (array) config('sharepoint_import.link_local_types', []);

        if ($types === [] || ! DocumentType::whereKey($c->documentTypeId)->where(fn ($q) => $q->whereIn('name', $types)->orWhereIn('code', $types))->exists()) {
            return null;
        }

        return Document::where('documentable_type', $match->documentableType)
            ->where('documentable_id', (string) $match->subject->id)
            ->where('document_type_id', $c->documentTypeId)
            ->where('sync_status', 'local')
            ->where(fn ($q) => $q->whereNull('source_app')->orWhere('source_app', 'local'))
            ->whereNull('app_id')
            ->orderBy('id')
            ->first();
    }

    private function matchSubject(string $folderName, string $subjectType): SubjectMatch
    {
        return $subjectType === 'employee'
            ? $this->employeeMatcher->match($folderName)
            : SubjectMatch::fromFornitore($this->matcher->match($folderName));
    }

    /** @return array<string, mixed> */
    private function attributes(SharePointFile $file, SubjectMatch $match, Classification $c): array
    {
        return [
            'company_id' => $match->subject->company_id,
            'documentable_type' => $match->documentableType,
            'documentable_id' => $match->subject->id,
            'document_type_id' => $c->documentTypeId,
            'name' => $file->name,
            // document_url è varchar(255): l'URL completo resta sempre in metadata.web_url.
            'document_url' => $file->webUrl !== null && strlen($file->webUrl) <= self::MAX_URL_LENGTH ? $file->webUrl : null,
            'status' => DocumentStatus::UPLOADED->value,
            'sync_status' => 'synced',
            'source_app' => 'sharepoint',
            'app_id' => $file->id,
            'app_drive_id' => $this->client->driveId(),
            'app_etag' => $file->etag,
            'ai_confidence_score' => $c->confidence,
            'emitted_at' => $file->modifiedAt,
            'metadata' => [
                'path' => $file->path,
                'web_url' => $file->webUrl,
                'match' => $match->kind,
                'classification_source' => $c->source,
                'needs_review' => $match->kind !== 'exact' || $c->documentTypeId === null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function row(SharePointFile $file, ?string $collaborator, ?SubjectMatch $match, string $kind, ?Classification $c, string $action, ?string $error = null): array
    {
        return [
            'path' => $file->path,
            'collaborator' => $collaborator,
            'fornitore_id' => $match?->subject?->id,
            'fornitore' => $match?->label,
            'match' => $kind,
            'document_type_id' => $c?->documentTypeId,
            'confidence' => $c?->confidence,
            'source' => $c?->source,
            'action' => $action,
            'error' => $error,
        ];
    }
}
