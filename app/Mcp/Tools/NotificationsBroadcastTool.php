<?php

declare(strict_types=1);

namespace Modules\NotificationCenter\Mcp\Tools;

use App\Enums\UserRole;
use App\Mcp\Attributes\ReadOnlyActions;
use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\User;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Modules\NotificationCenter\Jobs\SendBulkNotificationJob;
use Modules\NotificationCenter\Services\NotificationTemplateService;

#[Name('notifications-broadcast-tool')]
#[Description('Preview exact school-scoped recipient counts or dispatch a queued broadcast notification strictly within the active school (Admin only; always run preview before send with confirm=true).')]
#[IsDestructive]
#[ReadOnlyActions(['preview'])]
final class NotificationsBroadcastTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    private const int MAX_RECIPIENTS_DEFAULT = 2500;

    public static function isSafeActionUrl(?string $url): bool
    {
        if ($url === null || mb_trim($url) === '') {
            return true;
        }

        $trimmed = mb_trim($url);
        if (str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//')) {
            return true;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = mb_strtolower((string) ($parts['scheme'] ?? ''));

        return in_array($scheme, ['http', 'https'], true) && ! empty($parts['host']);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['notifications.send']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $rawAction = mb_strtolower(mb_trim((string) $request->get('action', 'preview')));
        $isReadOnly = $rawAction === 'preview';

        $user = $isReadOnly ? $this->requireAdmin($request) : $this->requireAdminWrite($request);
        $this->requirePermission($user, 'notifications.send', 'You are not permitted to send campus broadcasts.');
        $school = $this->school(forMutation: ! $isReadOnly);

        $safeUrlRule = static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value !== null && $value !== '' && (! is_string($value) || ! self::isSafeActionUrl($value))) {
                $fail('Action URL must be a valid http://, https://, or relative / URL.');
            }
        };

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['preview', 'send'])],
            'audience' => ['required', 'array', 'min:1', 'max:100'],
            'audience.*' => ['scalar'],
            'channels' => ['required', 'array', 'min:1', 'max:3'],
            'channels.*' => ['string', Rule::in(['database', 'mail', 'broadcast'])],
            'title' => ['required', 'string', 'max:200'],
            'content' => ['required', 'string', 'max:10000'],
            'type' => ['nullable', 'string', Rule::in(['info', 'success', 'warning', 'danger'])],
            'template_slug' => ['nullable', 'string', 'max:80'],
            'template_data' => ['nullable', 'array'],
            'action_url' => ['nullable', 'string', 'max:500', $safeUrlRule],
            'action_label' => ['nullable', 'string', 'max:80'],
            'confirm' => ['nullable', 'boolean'],
        ]);

        $templateSlug = isset($validated['template_slug']) && mb_trim((string) $validated['template_slug']) !== ''
            ? mb_trim((string) $validated['template_slug'])
            : null;
        if ($templateSlug !== null && ! app(NotificationTemplateService::class)->templateExists($templateSlug)) {
            throw new InvalidArgumentException("Notification template [{$templateSlug}] does not exist.");
        }

        // Resolve recipients strictly within the active school — never across tenants!
        $recipientIds = $this->resolveSchoolRecipientIds($school->id, $validated['audience']);
        $recipientCount = count($recipientIds);

        if ($validated['action'] === 'preview') {
            return Response::structured([
                'preview' => true,
                'requires_confirmation' => true,
                'school_id' => $school->id,
                'school_name' => $school->name,
                'recipient_count' => $recipientCount,
                'channels' => array_values(array_unique($validated['channels'])),
                'template_slug' => $templateSlug,
                'title' => $validated['title'],
                'exceeds_cap' => $recipientCount > self::MAX_RECIPIENTS_DEFAULT,
                'max_recipients_cap' => self::MAX_RECIPIENTS_DEFAULT,
                'next_step' => 'Confirm the recipient count and content with the administrator, then call notifications-broadcast-tool with action="send" and confirm=true.',
            ]);
        }

        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Sending a broadcast requires confirm=true after running action="preview".');
        }

        if ($recipientCount === 0) {
            throw new InvalidArgumentException('No active in-school recipients matched the target audience.');
        }

        if ($recipientCount > self::MAX_RECIPIENTS_DEFAULT) {
            throw new InvalidArgumentException('Recipient count exceeds the single-broadcast MCP safety cap ('.self::MAX_RECIPIENTS_DEFAULT.'). Narrow the target audience.');
        }

        $actions = [];
        if (isset($validated['action_url']) && mb_trim((string) $validated['action_url']) !== '') {
            $actions[] = [
                'url' => mb_trim((string) $validated['action_url']),
                'label' => mb_trim((string) ($validated['action_label'] ?? 'View details')),
            ];
        }

        SendBulkNotificationJob::dispatch(
            targetAudience: $recipientIds,
            channels: array_values(array_unique($validated['channels'])),
            title: $validated['title'],
            content: $validated['content'],
            type: (string) ($validated['type'] ?? 'info'),
            icon: null,
            actions: $actions,
            templateSlug: $templateSlug,
            templateData: is_array($validated['template_data'] ?? null) ? $validated['template_data'] : [],
            schoolId: $school->id,
        );

        return Response::structured([
            'queued' => true,
            'school_id' => $school->id,
            'recipient_count' => $recipientCount,
            'channels' => array_values(array_unique($validated['channels'])),
            'template_slug' => $templateSlug,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['preview', 'send'])->description('Always call preview first to inspect exact in-school recipient_count before send.')->required(),
            'audience' => $schema->array()->items($schema->string())->description('Target tokens scoped to the active school: "all", "all_students", "all_faculty", role names, or numeric user IDs.')->required(),
            'channels' => $schema->array()->items($schema->string()->enum(['database', 'mail', 'broadcast']))->description('Delivery channels (e.g. ["database"], ["database", "mail"]).')->required(),
            'title' => $schema->string()->max(200)->required(),
            'content' => $schema->string()->max(10000)->required(),
            'type' => $schema->string()->enum(['info', 'success', 'warning', 'danger']),
            'template_slug' => $schema->string()->max(80)->description('Optional built-in template slug from notifications-list-templates-tool.'),
            'template_data' => $schema->object()->description('Optional template variable values.')->withoutAdditionalProperties(false),
            'action_url' => $schema->string()->max(500)->description('Optional safe http://, https://, or relative / action URL.'),
            'action_label' => $schema->string()->max(80),
            'confirm' => $schema->boolean()->description('Set true after explicit confirmation for action="send".'),
        ];
    }

    /**
     * @param  array<int, mixed>  $audience
     * @return list<int>
     */
    private function resolveSchoolRecipientIds(int $schoolId, array $audience): array
    {
        $query = User::query()
            ->where('school_id', $schoolId)
            ->whereNull('suspended_at')
            ->whereNotIn('account_status', ['suspended', 'locked', 'inactive']);

        if (! in_array('all', $audience, true)) {
            $query->where(function (Builder $q) use ($audience): void {
                if (in_array('all_students', $audience, true)) {
                    $q->orWhere('role', 'student');
                }

                if (in_array('all_faculty', $audience, true)) {
                    $facultyRoles = class_exists(UserRole::class) && method_exists(UserRole::class, 'facultyRoleValues')
                        ? UserRole::facultyRoleValues()
                        : ['faculty'];
                    $q->orWhereIn('role', $facultyRoles);
                }

                $roles = array_values(array_filter(
                    $audience,
                    static fn (mixed $item): bool => is_string($item) && ! is_numeric($item) && ! in_array($item, ['all', 'all_students', 'all_faculty'], true),
                ));
                $ids = array_values(array_map(
                    'intval',
                    array_filter($audience, static fn (mixed $item): bool => is_numeric($item) && (int) $item > 0),
                ));

                if ($roles !== []) {
                    $q->orWhereIn('role', $roles);
                }
                if ($ids !== []) {
                    $q->orWhereIn('id', $ids);
                }
            });
        }

        return $query->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();
    }
}
