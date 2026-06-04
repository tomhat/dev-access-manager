# dev-access-manager

A lightweight PHP tool to manage temporary IP access for development environments.

## Why?

Have you ever needed temporary access to your development site?

Typical situations include:

- Allowing a client to review a development site for a few days
- Granting temporary access to an external developer or contractor
- Opening access during testing periods
- Working from a café, coworking space, hotel, or mobile hotspot
- Accessing your development environment while traveling
- Automatically revoking expired permissions

Many development environments are protected by IP restrictions or Basic Authentication. However, managing temporary access often becomes a manual and error-prone process.

Developers frequently end up editing `.htaccess` files, adding IP addresses, and later forgetting to remove them.

dev-access-manager was created to solve this problem with a simple, database-free approach.

## Features

- Temporary IP allowlist management
- Expiration date support
- Automatic cleanup of expired entries
- JSON Lines based storage
- Shared hosting friendly
- No database required
- `.htaccess` generation support
- Simple PHP deployment

## Example Use Cases

### Client Review

A client needs temporary access to a development site for one week.

Instead of manually updating `.htaccess` and remembering to remove the IP later, simply:

1. Register the IP address
2. Set an expiration date
3. Generate the allowlist
4. Let automatic cleanup remove expired entries

### Remote Development

You are traveling or working from a temporary location.

Your IP address changes because you are using:

- A hotel network
- A coworking space
- A café Wi-Fi connection
- Mobile tethering

Instead of manually updating server configuration files every time, temporarily authorize your current IP through the management interface.

## Design Goals

- No database dependency
- Shared hosting compatible
- Easy deployment
- Simple file-based storage
- Automatic expiration management

## Non Goals

This project is not intended to provide:

- Enterprise IAM
- LDAP integration
- OAuth authentication
- Firewall management
- Zero Trust networking

## Storage

Access records are stored using JSON Lines format.

Example:

~~~json
{"ip":"1.2.3.4","memo":"Client Review","expires_at":"2026-06-10 23:59:59"}
{"ip":"5.6.7.8","memo":"External Developer","expires_at":"2026-06-15 23:59:59"}
~~~

## Status

This project is currently under active development.

Contributions, feedback, issues, and pull requests are welcome.
