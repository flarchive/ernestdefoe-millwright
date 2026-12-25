# Threat model: Millwright (ernestdefoe/millwright)

## What this project does
Millwright is a Flarum 2 extension that installs, updates, removes and rolls back Flarum extensions and Flarum itself from the admin page, on any host including shared hosting. It runs Composer (bundled as a library) either in a subprocess or inside the web request, moves package directories in and out of vendor/ (old copies go to a trash folder for rollback), runs migrations, publishes assets, clears caches and checks the site answers afterwards. It also searches Packagist, reads release notes, and lets the admin manage Composer repositories, stability rules, auth tokens and the PHP binary path. Run state lives in plain files under storage/millwright.

In effect it is a bridge from "Flarum administrator" to "code execution on the server". That is by design for administrators, and the reason everything around that bridge matters.

## Where untrusted input enters
- The JSON API routes registered in extend.php under /api/millwright/* (src/Api/Controller). Every one must require an administrator. Any route reachable by a guest, a member or a moderator is the most serious class of bug here.
- bootstrap/web-reset.php and src/Host/UpdaterToken.php: an early bootstrap file that runs before Flarum boots and honours a one-time token (hash under storage/, one-minute lifetime) to hand config.php's database credentials to Flarum's own updater. This runs for unauthenticated requests; token guessing, reuse, timing, race or path issues here matter a lot.
- Opcache web reset (src/Host/Opcache.php honourWebReset), also reached from the early bootstrap.
- Network responses: Packagist search and metadata (src/Discover), release notes (src/Work/ReleaseNotes.php, rendered in the admin UI), the site-health self check, and the contents of downloaded packages' composer.json. Treat these as attacker-controlled (a malicious or compromised package listing, or a man in the middle on a misconfigured host): HTML or script reaching the admin page from them is in scope.
- Values the admin enters (package names, versions, repository URLs, auth tokens, PHP path) that end up in file paths, composer.json, auth.json or process arguments. The admin is trusted, but these values are also reachable through CSRF or a non-admin route if one exists, and package names come back from Packagist.
- Files under storage/millwright and the trash folder: paths built from package names must not escape their folder (traversal), and state files must not be readable from the web.
- Console commands (millwright:update, check, prune, status, repair-formatter, rebuild-assets) are run by the server owner and are trusted.

## Trust boundaries
- Guest → member → moderator → administrator. Only administrators may use any Millwright route. Moderators are NOT trusted with Millwright.
- Administrators are fully trusted: an administrator installing a package of their choice, or setting the PHP binary path, runs code by design and is not a finding on its own. It IS a finding if a lower role, a cross-site request, or an unauthenticated request can cause the same.
- Composer auth tokens are secrets even from the admin UI's responses: the config route reports which hosts have a credential, never the credential. Returning a token in any response or log is a finding.

## Components that matter most / least
- Most: src/Api/Controller (access checks), bootstrap/web-reset.php and src/Host/UpdaterToken.php, src/Apply (moving vendor/ directories, rollback, journal), src/Config (writing composer.json and auth.json), src/Work/ReleaseNotes.php and the admin JS that renders release notes and Packagist data.
- Less: src/Prune (trash retention), host capability reporting (src/Host/Capability.php), console output wording.
- Out of scope: vulnerabilities in Composer, Packagist or Flarum core themselves (report those upstream), tests/env-matrix (a developer harness), and anything that needs an attacker to already have shell or file-system write access on the server.

## How to exercise it
- `ext-test` runs the unit suite (tests/unit, PHPUnit) offline.
- `forum-start` serves a forum with Millwright enabled at http://127.0.0.1:8080/ (accounts admin, mod, alice, bob; password "password"). The scan has no network, so Packagist calls fail; reproduce access-control and file-path issues locally against the routes instead. `php flarum millwright:status` in /opt/flarum shows run state.

## How we rate severity
- Critical: code execution, file write outside the intended folders, or reading config.php secrets reachable by a guest or any member; any Millwright route that runs Composer or changes vendor/ reachable by a non-admin or by a cross-site request; reuse or forgery of the updater token.
- High: any other Millwright route reachable by a non-admin (reads included: installed versions and paths help attackers); a Composer auth token disclosed in a response, log or public file; stored XSS in the admin page from Packagist or release-notes content; path traversal from a package name that writes or deletes files within the forum install.
- Medium: issues that need an administrator to act on attacker-supplied input in a non-obvious way (for example pasting a hostile repository URL that then leads to file access outside storage/); state files readable over HTTP on a default install; a rollback that silently leaves the site on mixed versions.
- Low: denial of service that only an administrator can trigger, information an admin can already see, missing hardening with no demonstrated exploit.
- Administrator-only actions that do exactly what the admin asked (install this package, use this PHP binary) are not vulnerabilities.

## Anything to leave alone
- Composer running inside the web request on hosts without proc_open is intentional.
- Do not report that installing an extension runs its code; that is the product.
