<?php

namespace App\Support\Issues;

use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\Workspace;
use App\Support\RichText\Mentions;
use App\Support\RichText\TiptapDocument;
use Illuminate\Database\Eloquent\Builder;

/**
 * An issue as one self-contained piece of text, for handing to somebody — or something —
 * that cannot open Buggie: a coding agent, a chat, a ticket in another system.
 *
 * The CSV export is metadata only. What a person fixing a bug actually needs is the
 * description, the conversation, and what the reporter's browser saw, and none of that
 * fits a spreadsheet cell. The people pasting a sheet into an AI were really
 * reassembling this by hand.
 *
 * It is built for a reader, exactly as the issue page is, and for the same reasons:
 *
 * - A client gets public comments only, staff named as the workspace (`AuthorLabel`),
 *   mentions rewritten (`Mentions::forClients`), and no diagnostics.
 * - Internal comments appear to staff, labelled, so an agent does not quote one back
 *   to a client.
 * - Console, network and error text is staff only, as on the issue page.
 *
 * Add a field here and ask whether a client should have it.
 */
final class IssueBrief
{
    /** The tail of each buffer is the interesting part, and an agent has a context window. */
    private const CONSOLE_LINES = 20;

    private const NETWORK_LINES = 15;

    private const STACK_CHARS = 4000;

    public function __construct(
        private Workspace $workspace,
        private bool $staff,
    ) {}

    /**
     * Everything the brief reads, loaded up front. Strict mode turns a lazy load into an
     * exception, which in a streamed export means a file that stops partway.
     *
     * @return array<string, \Closure|string>
     */
    public function relations(): array
    {
        return [
            'status:id,name,category',
            'project:id,key,slug,name',
            'assignee:id,name',
            'reporter:id,name',
            'labels:id,name',
            'comments' => fn ($q) => $q->unless($this->staff, fn (Builder $c) => $c->public())->with('author:id,name'),
            'attachments',
            // Only staff are shown it, so only staff pay for it. Not limit()ed: a limit
            // on an eager load caps the whole batch, not each issue, and would leave
            // later issues in the chunk with no diagnostics at all.
            'reports' => fn ($q) => $this->staff
                ? $q->select(['id', 'issue_id', 'environment', 'console', 'network', 'error', 'created_at'])
                : $q->whereRaw('1 = 0'),
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(Issue $issue): array
    {
        $report = $this->staff ? $issue->reports->first() : null;

        return [
            'key' => $issue->key,
            'title' => $issue->title,
            'url' => workspace_url($this->workspace->slug, "issues/{$issue->key}"),
            'project' => $issue->project->name,
            'status' => $issue->status->name,
            'state' => $issue->status->category->value,
            'type' => $issue->type->value,
            'priority' => $issue->priority->label(),
            'assignee' => $this->name($issue->assignee),
            'reporter' => $this->name($issue->reporter),
            'labels' => $issue->labels->pluck('name')->all(),
            'created_at' => $issue->created_at?->toIso8601String(),
            'description' => $this->text($issue->description),
            'comments' => $issue->comments->map(fn (Comment $comment) => [
                'author' => AuthorLabel::for(
                    $comment->author,
                    $this->workspace,
                    $this->staff,
                    $comment->source === 'system' ? null : ($comment->author_name ?? $comment->author_email),
                ),
                'at' => $comment->created_at->toIso8601String(),
                'internal' => $comment->is_internal,
                'text' => $this->text($comment->body),
            ])->all(),
            'attachments' => $issue->attachments->map(fn (Attachment $attachment) => [
                'filename' => $attachment->filename,
                'mime' => $attachment->mime,
                // The signed-in route, not a temporary storage URL: it checks the
                // issue's visibility on every read, and it does not expire in a file
                // that is read tomorrow.
                'url' => route('attachments.show', $attachment),
            ])->all(),
            'diagnostics' => $report === null ? null : [
                'occurrences' => $issue->occurrence_count,
                'page' => $report->environment['url'] ?? null,
                'browser' => $report->environment['user_agent'] ?? null,
                'release' => $report->environment['release'] ?? null,
                'error' => $report->error === null ? null : [
                    'message' => $report->error['message'] ?? null,
                    'stack' => isset($report->error['stack'])
                        ? mb_substr((string) $report->error['stack'], 0, self::STACK_CHARS)
                        : null,
                ],
                'console' => array_slice((array) $report->console, -self::CONSOLE_LINES),
                'network' => array_slice((array) $report->network, -self::NETWORK_LINES),
            ],
        ];
    }

    public function toMarkdown(Issue $issue): string
    {
        $data = $this->toArray($issue);

        $out = ["# {$data['key']}: ".$this->line($data['title']), ''];

        $facts = array_filter([
            'Project' => $data['project'],
            'Status' => $data['status'],
            'Type' => $data['type'],
            'Priority' => $data['priority'],
            'Assignee' => $data['assignee'],
            'Reported by' => $data['reporter'],
            'Labels' => implode(', ', $data['labels']),
            'Reported' => $data['created_at'],
            'Link' => $data['url'],
        ]);

        foreach ($facts as $label => $value) {
            $out[] = "- **{$label}:** ".$this->line((string) $value);
        }

        $out[] = '';
        $out[] = '## Description';
        $out[] = '';
        $out[] = $data['description'] !== '' ? $data['description'] : '_No description._';

        if ($data['comments'] !== []) {
            $out[] = '';
            $out[] = '## Discussion';

            foreach ($data['comments'] as $comment) {
                $internal = $comment['internal'] ? ' (internal note — not visible to the client)' : '';
                $out[] = '';
                $out[] = '**'.$this->line($comment['author'])."** · {$comment['at']}{$internal}";
                $out[] = '';
                $out[] = $this->quote($comment['text']);
            }
        }

        if ($data['diagnostics'] !== null) {
            $out = [...$out, ...$this->diagnosticsMarkdown($data['diagnostics'])];
        }

        if ($data['attachments'] !== []) {
            $out[] = '';
            $out[] = '## Attachments (sign in to open)';
            $out[] = '';

            foreach ($data['attachments'] as $attachment) {
                $out[] = "- {$this->line($attachment['filename'])} ({$attachment['mime']}): {$attachment['url']}";
            }
        }

        return implode("\n", $out)."\n";
    }

    /** @return array<int, string> */
    private function diagnosticsMarkdown(array $diagnostics): array
    {
        $out = ['', '## What the reporter\'s browser saw', ''];

        foreach (['page' => 'Page', 'browser' => 'Browser', 'release' => 'Release'] as $key => $label) {
            if (! empty($diagnostics[$key])) {
                $out[] = "- **{$label}:** ".$this->line((string) $diagnostics[$key]);
            }
        }

        if ($diagnostics['occurrences'] > 1) {
            $out[] = "- **Reported:** {$diagnostics['occurrences']} times";
        }

        if (! empty($diagnostics['error']['message'])) {
            $out[] = '';
            $out[] = '### Error';
            $out[] = '';
            $out[] = $this->fence($diagnostics['error']['message']."\n".($diagnostics['error']['stack'] ?? ''));
        }

        if ($diagnostics['console'] !== []) {
            $out[] = '';
            $out[] = '### Console (most recent last)';
            $out[] = '';
            $out[] = $this->fence(implode("\n", array_map(
                fn ($entry) => strtoupper((string) ($entry['level'] ?? 'log')).' '.($entry['message'] ?? ''),
                $diagnostics['console'],
            )));
        }

        if ($diagnostics['network'] !== []) {
            $out[] = '';
            $out[] = '### Requests (most recent last)';
            $out[] = '';
            $out[] = $this->fence(implode("\n", array_map(
                fn ($entry) => trim(($entry['method'] ?? '').' '.($entry['url'] ?? '').' '.($entry['status'] ?? '')),
                $diagnostics['network'],
            )));
        }

        return $out;
    }

    /** Plain text, with mentions of staff rewritten for a client reader. */
    private function text(?array $document): string
    {
        return TiptapDocument::toPlainText(
            $this->staff ? $document : Mentions::forClients($document, $this->workspace),
        );
    }

    private function name(?\App\Models\User $user): ?string
    {
        return $user === null ? null : AuthorLabel::for($user, $this->workspace, $this->staff);
    }

    /** One line: a title or a name must not be able to start a new heading. */
    private function line(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    private function quote(string $text): string
    {
        return implode("\n", array_map(fn ($line) => '> '.$line, explode("\n", $text)));
    }

    /**
     * A code fence the content cannot close. Console output is whatever the page logged,
     * and a stray ``` in it would otherwise end the block and turn the rest into
     * instructions to whatever reads the file.
     */
    private function fence(string $content): string
    {
        $ticks = '```';

        while (str_contains($content, $ticks)) {
            $ticks .= '`';
        }

        return "{$ticks}\n".rtrim($content)."\n{$ticks}";
    }
}
