<?php

declare(strict_types=1);

namespace Modules\NotificationCenter\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\NotificationCenter\Services\NotificationTemplateService;

#[Name('notifications-list-templates-tool')]
#[Description('List available NotificationCenter broadcast templates, categories, and required variables (Admin only).')]
#[IsReadOnly]
final class NotificationsListTemplatesTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['notifications.view', 'notifications.send']);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireAdmin($request);
        $this->requireAnyPermission($user, ['notifications.view', 'notifications.send'], 'You are not permitted to view notification templates.');

        $validated = $request->validate([
            'category' => ['nullable', 'string', 'max:80'],
            'slug' => ['nullable', 'string', 'max:80'],
        ]);

        $service = app(NotificationTemplateService::class);

        if (isset($validated['slug']) && mb_trim((string) $validated['slug']) !== '') {
            $slug = mb_trim((string) $validated['slug']);

            return Response::structured([
                'exists' => $service->templateExists($slug),
                'template' => $service->templateExists($slug) ? $service->getTemplateInfo($slug) : null,
            ]);
        }

        $templates = isset($validated['category']) && mb_trim((string) $validated['category']) !== ''
            ? $service->getTemplatesByCategory(mb_trim((string) $validated['category']))
            : $service->getAllTemplatesInfo();

        return Response::structured([
            'count' => count($templates),
            'templates' => $templates,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()->max(80)->description('Optional template category filter.'),
            'slug' => $schema->string()->max(80)->description('Optional specific template slug to inspect.'),
        ];
    }
}
