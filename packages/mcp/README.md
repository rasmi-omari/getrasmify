# getrasmify-mcp

[MCP](https://modelcontextprotocol.io) server for the [GetRasmify](https://getrasmify.com) image API, over stdio. Node 20+.

```json
{
  "mcpServers": {
    "getrasmify": { "command": "npx", "args": ["-y", "getrasmify-mcp"], "env": { "RASMIFY_API_KEY": "your-key" } }
  }
}
```

| Tool | What it does |
| --- | --- |
| `process_image` | Runs one operation on a local file and writes the result to a new file. Costs credits. |
| `get_account` | Reports the plan and remaining credits. |

Both paths must be absolute. Files that are not JPEG, PNG, WebP or GIF are refused before anything is uploaded, and an existing output file is never overwritten.

Failed calls return `isError` with `code`, `status` and, for `402`, `required_credits` and `available_credits`. If `result_url` is present the image was processed and charged but could not be saved; the link works for 7 days.
