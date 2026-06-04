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

1. `README.md`
2. `docs/design.md`
3. GitHub Issues
4. Existing source code and tests

## Task Planning Policy

Before starting implementation:

1. Read the relevant README, design documents, and GitHub Issues.
2. Analyze the requested task.
3. Break the work into smaller executable tasks.
4. Identify dependencies between tasks.
5. Determine the required quality level for each task.
6. Present an implementation plan before making large changes.
7. Prefer small and reviewable changes.

Do not immediately start large-scale implementation without first creating a task breakdown.

## Model Selection Policy

When multiple AI models or agents are available, choose the lowest-cost model capable of safely and correctly completing the task.

The goal is not to use the most powerful model everywhere.

The goal is to achieve the best cost-performance ratio while maintaining quality.

Low-cost models are suitable for:

- Documentation formatting
- Markdown cleanup
- Boilerplate generation
- Simple bug fixes
- Test generation
- File organization
- Refactoring with clear requirements
- Search and analysis tasks

High-capability models should be used for:

- Architecture design
- Security-sensitive code
- Access control logic
- Requirement analysis
- Complex debugging
- Design reviews
- Final implementation validation
- Server configuration and `.htaccess` related decisions

Preferred workflow:

1. Analyze requirements
2. Break work into tasks
3. Delegate simple tasks to lower-cost models
4. Use higher-capability models for architecture and critical decisions
5. Review all generated work before merging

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

- `JsonlStore`
- `AccessEntry`
- `AccessRepository`
- `IpDetector`
- `HtaccessWriter`
- `cleanup.php`
- `public/index.php`

Keep JSON Lines storage as an implementation detail. The project value is temporary development access management, not a generic JSON Lines database.

## Implementation Priorities

1. Issue #1: v0.1 MVP
2. Issue #2: JSON Lines Storage
3. Issue #3: `.htaccess` Generator

## Security Rules

- Do not overwrite unrelated `.htaccess` content
- Use marker-based updates
- Exclude expired entries
- Validate IP addresses
- Use file locking
- Prefer atomic writes
- Never commit real access data or secrets

## Documentation Rules

Keep documentation practical and user-facing.

Update documentation when behavior changes.

## Worklog Style

When completing a task, summarize:

- What was implemented
- Files changed
- How to test it
- Known limitations

Prefer small, reviewable changes over large rewrites.
