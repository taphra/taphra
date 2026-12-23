# Taphra documentation

<!-- github-only -->
> These guides are published at **https://taphra.dev/docs/**, with navigation, search and the latest version. The files here are their source.
<!-- /github-only -->

These guides cover Taphra 1.x for PHP 8.2 and later, in the order you are likely to need them. Each page covers one topic and links to the others where they meet. Examples use the layout of the `taphra/skeleton` starter.

## Start here

1. [Getting started](getting-started.md): requirements, installing a new app, the skeleton's layout, a first page and a first JSON endpoint.
2. [Configuration and environments](configuration.md): the YAML files, environment sections, `APP_ENV`, secrets and the settings that matter in production.

## Building an app

3. [Routing and controllers](routing.md): `routes.yml`, named routes, route groups and middleware, routes from packages, controller actions and their helpers.
4. [Views and helpers](views.md): templates, layouts, elements, escaping, forms and the HTML helpers.
5. [Requests and validation](requests.md): reading input, uploads, the validator and form requests.
6. [REST APIs](rest-apis.md): JSON controllers, CRUD controllers, API resources and OpenAPI output.

## Data

7. [Database](database.md): connections, migrations (from more than one folder), foreign keys, seeders and factories, transactions, and which query API to use.
8. [DataStores](datastores.md): one class per table, the query builder, casts, relations, scopes, hooks and pagination.
9. [SqlQuery](SqlQuery.md): the query builder for joins, sub-queries, CTEs, window functions, upserts and raw SQL with bindings.

## Security

10. [Authentication](authentication.md): sessions, remember-me, password hashing, JWT, two-factor codes and policies.
11. [Security](security.md): CSRF, cookies and sessions, escaping, encryption, rate limiting, the defaults, and a production checklist.

## AI

12. [AI](ai.md): providers, streaming, structured output, tools and the agent loop, conversations and prompt templates.
13. [MCP server](mcp.md): exposing tools, resources and prompts to MCP clients over stdio and HTTP.
14. [AI builder](ai-builder.md): `ai:build`, `ai:fix` and `ai:rollback` (a preview feature).

## Application services

15. [Queues](queues.md): jobs, drivers and workers.
16. [Cache](cache.md): cache drivers, the cache API and locks.
17. [Events](events.md): emitting and listening to events.
18. [Scheduler](scheduler.md): recurring tasks from one cron entry.
19. [Email](email.md): transports, templates with placeholders, attachments, and sending from a queue job.
20. [Localisation](localisation.md): translations, plural rules, the locale middleware and `lang:scan`.
21. [Billing](billing.md): customers, subscriptions and webhooks with Stripe.

## Architecture

22. [Service container and providers](container.md): bindings, autowiring and service providers.
23. [Logging and debugging](logging.md): log drivers and levels, request IDs, the request log and the REPL.

## Testing and operations

24. [Testing](testing.md): in-process HTTP tests (JSON, HTML pages and redirects, raw bodies), a database in tests and faking AI providers.
25. [Command line](cli.md): every `php taphra` command.
26. [Deployment](deployment.md): php-fpm, FrankenPHP worker mode, `php taphra optimize`, workers and cron.
27. [Upgrading](upgrading.md): the version policy, upgrade notes ([1.0.0 to 1.0.1](upgrade/1.0.0-1.0.1.md), [1.0.1 to 1.0.2](upgrade/1.0.1-1.0.2.md), [1.0.2 to 1.1.0](upgrade/1.0.2-1.1.0.md), [1.1.0 to 1.1.1](upgrade/1.1.0-1.1.1.md), [1.1.1 to 1.1.2](upgrade/1.1.1-1.1.2.md)) and moving from pre-release copies to 1.0.

## Tutorials

Step-by-step builds of small apps:

- [Hello world](tutorials/01-hello-world.md)
- [A REST API](tutorials/02-rest-api.md)
- [An AI chatbot](tutorials/03-ai-chatbot.md)
- [An MCP server](tutorials/04-mcp-server.md)
- [An agent with tools](tutorials/05-agent-with-tools.md)

## Reference

- [How Taphra compares](framework-comparison.md) with Laravel, Symfony and others.
- [Changelog](../CHANGELOG.md).
- The bundled libraries, usable without the framework: [db](../packages/db/README.md), [validator](../packages/validator/README.md), [container](../packages/container/README.md), [crypt](../packages/crypt/README.md), [l10n](../packages/l10n/README.md), [ai](../packages/ai/README.md), [billing](../packages/billing/README.md).

Found a mistake in these pages? Open an issue or a pull request; [CONTRIBUTING.md](../CONTRIBUTING.md) explains how.
