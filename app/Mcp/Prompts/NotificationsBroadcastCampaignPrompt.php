<?php

declare(strict_types=1);

namespace Modules\NotificationCenter\Mcp\Prompts;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('notifications-broadcast-campaign-prompt')]
#[Description('Guided preview-first workflow to compose, verify recipient counts, and safely queue a school-scoped broadcast notification.')]
final class NotificationsBroadcastCampaignPrompt extends Prompt
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin(['notifications.send']);
    }

    /** @return list<Argument> */
    public function arguments(): array
    {
        return [
            new Argument('message_goal', 'What you need to notify campus users about.', required: true),
            new Argument('audience', 'Target audience within the active school (all, all_students, all_faculty, roles).', required: false),
        ];
    }

    /** @return list<Response> */
    public function handle(Request $request): array
    {
        $user = $this->requireAdmin($request);
        $this->requirePermission($user, 'notifications.send', 'You are not permitted to compose broadcast notifications.');

        $goal = is_scalar($request->get('message_goal')) ? mb_trim((string) $request->get('message_goal')) : 'Campus notification';
        $audience = is_scalar($request->get('audience')) ? mb_trim((string) $request->get('audience')) : 'all';

        return [
            Response::text(
                "Prepare a strictly school-scoped broadcast for: {$goal} (audience: {$audience}).\n"
                ."1. Read `module://notification-center/templates` or call `notifications-list-templates-tool` to choose an appropriate template.\n"
                ."2. Call `notifications-broadcast-tool` with `action: \"preview\"` and present the exact in-school `recipient_count`, channels, and message text.\n"
                .'3. Only call `action: "send"` with `confirm: true` after explicit administrator approval.'
            )->asAssistant(),
        ];
    }
}
