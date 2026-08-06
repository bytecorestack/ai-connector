# AI Connector – MCP for Claude, ChatGPT, Gemini & More

**Connect Claude, ChatGPT, Gemini, Cursor, Windsurf, and any MCP-compatible AI assistant to your WordPress site.**

AI Connector turns your WordPress site into a fully working [Model Context Protocol (MCP)](https://modelcontextprotocol.io/) endpoint — the open standard that lets AI assistants take real action inside WordPress instead of just talking about it.

## Features

- **316+ WordPress AI tools** across 26 categories — content, commerce, SEO, media, users, taxonomies, menus, plugins, cache, forms, LMS, analytics, security, and more
- **OAuth 2.0 with PKCE** — full authorization code flow with Dynamic Client Registration (RFC 7591) and discovery endpoints (RFC 8414); no static API key to leak or rotate
- **Multi-client** — works with Claude (Anthropic), ChatGPT (OpenAI), Gemini (Google), Cursor, Windsurf, and any MCP 2025-11-25-compatible client
- **Auto-detects WooCommerce, Elementor, ACF, Gravity Forms, MonsterInsights, Sucuri Security, TranslatePress, and more** — extra tools activate automatically when those plugins are present
- **Activity log** — every tool call is recorded locally in your own database; sensitive values are automatically redacted before writing
- **Self-hosted fonts** — no external requests to Google Fonts or any CDN; fully self-contained
- **Zero telemetry** — no analytics, no tracking, no outbound requests beyond what your AI client explicitly requests

## Requirements

- WordPress 6.2 or later
- PHP 7.4 or later

## Installation

1. Download the latest release from the [Releases](https://github.com/bytecorestack/ai-connector/releases) page.
2. In your WordPress admin, go to **Plugins → Add New → Upload Plugin**.
3. Upload the zip file and click **Install Now**, then **Activate**.
4. Go to **Settings → AI Connector** and enable the MCP server.
5. Connect your AI client using the OAuth authorization URL shown in the dashboard.

## Connecting an AI Client

### Claude Desktop / Claude Code

Add the following to your MCP client config (replace `yoursite.com` with your domain):

```json
{
  "mcpServers": {
    "wordpress": {
      "url": "https://yoursite.com/wp-json/bcs-mcp/v1/mcp"
    }
  }
}
```

### Cursor / Windsurf

Use the same URL in the MCP server settings under your AI tool's configuration panel.

## What Can an AI Agent Do?

- Draft and publish posts, generate featured images, manage tags
- View and refund WooCommerce orders, extend coupons, update stock
- Fix missing or duplicate SEO metadata across all pages
- Moderate comments, manage menus, update Elementor or Bricks pages
- Trigger UpdraftPlus backups, manage FluentCRM contacts, run Site Health diagnostics
- Pull analytics from MonsterInsights, check security status via Sucuri, translate content via TranslatePress
- Clear cache, check database size, restore post revisions
- Pull Gravity Forms / WPForms / Ninja Forms entries into a summary

## What's New in 1.2.0

- **96+ new tools** — total now 316+ across all supported integrations
- **New integrations:** MonsterInsights, Sucuri Security, TranslatePress, WP Mail SMTP configuration status
- **Self-hosted fonts** — admin panel no longer makes any requests to Google Fonts CDN; DM Sans and DM Mono are now fully bundled

## Security

- Every tool call is checked against the connecting user's actual WordPress capabilities
- No MCP tool can ever create a new WordPress user
- Role changes require the `promote_users` capability specifically
- OAuth tokens are stored locally; nothing is relayed through a third-party cloud

## Links

- [Plugin homepage](https://bytecorestack.com/plugins/ai-connector/)
- [WordPress.org listing](https://wordpress.org/plugins/bcs-mcp-manager/)
- [Support forum](https://wordpress.org/support/plugin/bcs-mcp-manager/)
- [Model Context Protocol specification](https://modelcontextprotocol.io/)

## License

GPL-2.0-or-later. See [LICENSE](LICENSE) for details.
