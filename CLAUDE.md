# CLAUDE.md

This file provides guidance for Claude Code when working in this repository.

## Project Overview

`dev-access-manager` is a lightweight PHP tool to manage temporary IP access for development environments.

The project is intended for small development sites, shared hosting environments, and simple PHP deployments where a database is unnecessary or unavailable.

Primary use cases:

- Temporarily allowing a client to review a development site
- Granting access to an external developer or contractor
- Allowing the maintainer to access a development environment from a temporary location such as a café, hotel, coworking space, or mobile hotspot
- Automatically revoking expired access permissions
- Generating `.htaccess` allowlist rules safely

## Source of Truth

Before implementing changes, read these files in this order:

1. `README.md` — project purpose, user-facing explanation, and use cases
2. `docs/design.md` — design goals, scope, and non-goals
3. GitHub Issues — implementation tasks and acceptance criteria
4. Existing source code and tests

If requirements conflict, prefer this order:

1. Security and safety of access-control behavior
2. `docs/design.md`
3. GitHub Issues
4. `README.md`
5. Existing implementation details

## Development Policy

This project should stay simple, readable, and suitable for shared hosting.

Prefer:

- Plain PHP
- Minimal dependencies
- Clear file-based storage
- Small classes with obvious responsibilities
- Explicit error handling
- Safe defaults
- Human-readable data files

Avoid:

- Framework lock-in
- Heavy dependency injection containers
- Database requirements for the core feature set
- Complex build steps
- Server-specific assumptions unless documented
- Destructive writes to `.htaccess`

## Expected Architecture

Initial components may include:

- `JsonlStore` — low-level JSON Lines file storage
- `AccessEntry` — access record value object or data model
- `AccessRepository` — domain-level access entry operations
- `IpDetector` — current client IP detection
- `HtaccessWriter` — marker-based `.htaccess` allowlist generation
- `cleanup.php` — CLI cleanup for expired entries
- `public/index.php` — simple management interface

Keep JSON Lines storage as an implementation detail. The project value is temporary development access management, not a generic JSON Lines database.

## Implementation Priorities

Start with GitHub Issues in order:

1. Issue #1: v0.1 MVP
2. Issue #2: JSON Lines Storage
3. Issue #3: `.htaccess` Generator

For each issue:

1. Read the issue body carefully
2. Check related README/design sections
3. Implement the smallest useful version
4. Add or update tests where practical
5. Update documentation if behavior changes
6. Summarize what changed and what remains

## Security Rules

This project edits access-control data, so be conservative.

Requirements:

- Do not overwrite unrelated `.htaccess` content
- Use marker-based updates for generated `.htaccess` sections
- Exclude expired entries from generated allowlists
- Validate IP addresses before writing them
- Avoid trusting arbitrary forwarded headers by default
- Use file locking for writes
- Prefer atomic writes when replacing generated files
- Never commit real access data, real IP allowlists, secrets, passwords, or server-specific private configuration

Recommended `.htaccess` markers:

~~~apache
# BEGIN dev-access-manager
Require ip 1.2.3.4
Require ip 5.6.7.8
# END dev-access-manager
~~~

## File and Directory Guidelines

Suggested structure:

~~~text
dev-access-manager/
├── README.md
├── CLAUDE.md
├── LICENSE
├── composer.json
├── public/
│   └── index.php
├── src/
│   ├── AccessEntry.php
│   ├── AccessRepository.php
│   ├── HtaccessWriter.php
│   ├── IpDetector.php
│   └── JsonlStore.php
├── data/
│   └── .gitkeep
├── bin/
│   └── cleanup.php
├── docs/
│   ├── design.md
│   ├── install.md
│   └── shared-hosting.md
└── tests/
    └── JsonlStoreTest.php
~~~

`data/` should not contain real runtime data in the repository.

## Documentation Rules

Keep documentation practical and user-facing.

When adding features, update one of these if needed:

- `README.md` for user-visible overview and usage
- `docs/design.md` for design decisions and scope
- `docs/install.md` for setup instructions
- Issue comments or PR descriptions for implementation notes

Do not let documentation describe features that are not implemented unless they are clearly marked as planned.

## Worklog Style

When completing a task, summarize:

- What was implemented
- Files changed
- How to test it
- Known limitations or follow-up issues

Prefer small, reviewable changes over large rewrites.
