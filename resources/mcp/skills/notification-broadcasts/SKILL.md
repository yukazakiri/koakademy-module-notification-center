---
name: notification-broadcasts
description: Admin workflow for preview-first, strictly school-scoped NotificationCenter broadcasts via MCP.
---

# NotificationCenter MCP Workflow

1. Read `module://notification-center/templates` or call `notifications-list-templates-tool` to inspect available templates and variables.
2. Always call `notifications-broadcast-tool` with `action: "preview"` first to verify the exact active in-school `recipient_count` and channels.
3. Never dispatch without explicit administrator confirmation (`confirm: true`).
4. Broadcasts are strictly confined to active, non-suspended users belonging to the active school and capped for safety.
