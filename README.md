# Typesense PHP Client

Official PHP client for the Typesense API: https://github.com/typesense/typesense

[Typesense](https://typesense.org) is an open source search engine for developers and AI agents. It combines typo-tolerant keyword search with vector, semantic, hybrid, and geo search through one REST API. The quickest way to get a server is [Typesense Cloud](https://cloud.typesense.org), which runs it as a managed cluster. The server is open source, so you can also self-host it.

## Documentation

- [Typesense API reference](https://typesense.org/docs/latest/api/): every endpoint, with PHP examples.
- [Build a search application](https://typesense.org/docs/guide/building-a-search-application.html): a walk-through from creating a collection to the first search.
- [llms.txt](https://typesense.org/docs/llms.txt): an index of the documentation for LLMs and coding agents. [llms-full.txt](https://typesense.org/docs/llms-full.txt) has the whole documentation in one file.
- Markdown with only PHP samples: on docs pages that have code samples, replace `.html` with `.php.md`, for example [search.php.md](https://typesense.org/docs/latest/api/search.php.md).

## Installation

```
composer require php-http/curl-client typesense/typesense-php
```

You can also add `typesense/typesense-php` to your project's `composer.json`.

Typesense uses [HTTPlug](http://httplug.io/) as an abstraction layer for an HTTP client. You'll find the List of supported HTTP clients & adapters [here](http://docs.php-http.org/en/latest/clients.html). Please be sure to install a supported client.

## Get a Typesense server

To use this client you need a Typesense host and an API key.

- **Typesense Cloud:** a managed cluster, with no servers to run or upgrade. [Create a cluster](https://cloud.typesense.org), then generate API keys from the cluster's page. Your nodes look like `xxx.a1.typesense.net`, on port `443` over `https`. A new account can start with a free-tier cluster.
- **Self-hosted:** run the open source server on your own infrastructure. With Docker:

  ```shell
  docker run -p 127.0.0.1:8108:8108 -v "$(pwd)/typesense-data:/data" typesense/typesense:30.2 \
    --data-dir /data --api-key=xyz --enable-cors
  ```

  Your node is then `localhost`, on port `8108` over `http`. See the [installation guide](https://typesense.org/docs/guide/install-typesense.html) for packages and binaries.

Both run the same server and API, so this client works the same with either.

## Usage

Here are some examples that walk you through how to use the client: [examples](examples)

### Escaping filter values

Use `Typesense\FilterBy::escapeString()` to safely use string values in `filter_by`:

```php
use Typesense\FilterBy;

$filterValue = "The 17\" O'Conner && O`Series \n OR a || 1%2 book? (draft), [alpha]";
$filterBy = 'tags:=' . FilterBy::escapeString($filterValue);
```

## Laravel Scout

If you're building with Laravel, [Laravel Scout](https://github.com/laravel/scout) has a Typesense engine that uses this client. Install `typesense/typesense-php` alongside Scout, then follow the [Typesense section of the Scout docs](https://laravel.com/docs/scout#typesense) to configure it.

## Compatibility

| Typesense Server | typesense-php |
|------------------|---------------|
| \>= v30.0        | \>= v6.0.0    |
| \>= v28.0        | \>= v5.0.0    |
| \>= v26.0        | \>= v4.9.0    |
| \>= v0.23.0      | \>= v4.8.0    |
| \>= v0.21.0      | \>= v4.7.0    |
| \>= v0.20.0      | \>= v4.6.0    |
| \>= v0.19.0      | \>= v4.5.0    |
| \>= v0.18.0      | \>= v4.4.0    |
| \>= v0.17.0      | \>= v4.2.0    |
| \>= v0.16.0      | \>= v4.1.0    |
| \>= v0.15.0      | \>= v4.0.0    |

`->items` on synonym sets and curation sets requires typesense-php >= v6.1.0.

## Using Typesense with AI coding agents

Coding agents write better Typesense code when they read the current docs instead of relying on training data.

- Add this to your project's `AGENTS.md` (or `CLAUDE.md`, `.cursor/rules`, or your agent's equivalent):

  ```markdown
  This project uses Typesense through the typesense/typesense-php PHP client (https://github.com/typesense/typesense-php).
  - Docs index for agents: https://typesense.org/docs/llms.txt
  - PHP examples: on Typesense docs pages that have code samples, replace .html with .php.md, e.g. https://typesense.org/docs/latest/api/search.php.md
  - Use a search-only API key in any client-side code; keep the admin key on the server.
  ```

- If you use Typesense Cloud, connect your agent to the [Typesense Cloud MCP server](https://typesense.org/docs/guide/typesense-cloud/mcp-server.html) so it can create clusters and collections, import and search data, and manage API keys, within the permissions you grant when you connect it. In Claude Code, add the server:

  ```shell
  claude mcp add --transport http typesense-cloud https://cloud.typesense.org/mcp/v1
  ```

  Then open a new Claude Code session, run `/mcp`, select `typesense-cloud`, and choose Authenticate. The guide covers Codex, Cursor, VS Code, ChatGPT, and other MCP clients.

## Contributing

Bug reports and pull requests are welcome on GitHub at [typesense/typesense-php](https://github.com/typesense/typesense-php).

## Development

Run linter:

```shell script
composer run-script lint:fix
```

Run Typesense Server:

```shell script
composer run-script typesenseServer
```

Run tests:

```shell script
docker compose up
cp phpunit.xml.dist phpunit.xml
composer run-script test
```

## Credits

This client was originally developed by [Abdullah Al-Faqeir](https://github.com/abdullahfaqeir) from
[DevLoops](https://github.com/devloopsnet) and was 
[adopted](https://github.com/devloopsnet/typesense-php/issues/4) as the official PHP client library for Typesense in Oct 2020.

Ongoing development and support is now provided by Typesense, in addition to our collaborators.
