# Alpha Care chatbot (WordPress plugin)

An AI chat assistant for alphacareit.com, packaged as a WordPress plugin.

| Path | What it is |
|---|---|
| `alphacare-chat/` | The plugin (PHP): chat widget, knowledge base (`includes/knowledge.php`), settings. |
| `preview/` | A local preview page and server for trying the widget without WordPress. |
| `knowledge/` | The questions and answers the assistant was built from. |
| `How to install the Alpha Care chatbot.txt` | Install steps. |

The plugin's AI key is not stored here. Enter it on the plugin's WordPress settings page, or add
`define( 'ACCHAT_API_KEY', '...' );` to `wp-config.php` (that takes priority).

---
MIT licence (see `LICENSE`); bundled third-party libraries keep their own licences.
