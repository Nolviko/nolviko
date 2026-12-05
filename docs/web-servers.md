# Web servers

Nolviko runs on **Apache**, **LiteSpeed** (LiteSpeed Enterprise and OpenLiteSpeed) and **nginx** with PHP-FPM.

| Web server | Document root | What to set up |
|---|---|---|
| Apache | the Nolviko folder or its `public/` folder | nothing: the shipped `.htaccess` files do the work (`AllowOverride All`, mod_rewrite) |
| LiteSpeed Enterprise (common on shared hosting) | the Nolviko folder or its `public/` folder | nothing: it reads the same `.htaccess` files as Apache |
| OpenLiteSpeed | the Nolviko folder or its `public/` folder | `.htaccess` rewrite rules switched on for the virtual host (`autoLoadHtaccess`) |
| nginx + PHP-FPM | **always `public/`** | the server block in [`nginx-example.conf`](nginx-example.conf) |

Pointing the document root at `public/` is the best choice on every server: then nothing outside `public/` can be
reached from the web at all.

## Apache and LiteSpeed

Upload the ZIP, open the site and follow the installer. The root `.htaccess` sends every request into `public/`,
and `public/.htaccess` sends everything that is not a real file to `index.php`. `config/`, `storage/`, `vendor/`
and the other private folders are never served.

OpenLiteSpeed reads only the rewrite rules from `.htaccess`, not access rules such as `Require all denied`. That is
enough: the rewrite rule sends every request into `public/`, so private folders cannot be reached. Rewrite support
must be on for the virtual host (`rewrite { enable 1  autoLoadHtaccess 1 }`); restart OpenLiteSpeed after the first
upload so that it reads the new `.htaccess` files.

## nginx

nginx does not read `.htaccess`. Use [`nginx-example.conf`](nginx-example.conf) and change three things: the domain,
the path of the `public/` folder and the PHP-FPM socket. Then reload nginx (`nginx -t && nginx -s reload`).

- The document root must be `public/`. If it points at the Nolviko folder by mistake, the forum does not start at
  all (there is no `index.php` there), so the mistake is visible at once.
- The forum must run at the root of a domain or subdomain (`forum.example.com`), not below a path such as
  `example.com/forum/`.
- Only two PHP files may run: `index.php` and `update-recovery.php`, which Nolviko writes to `public/` while an
  update runs. The example allows exactly these two.
- If the forum answers on a port other than 80 or 443, uncomment the `HTTP_HOST` line in the example (Debian and
  Ubuntu pass the host name without its port, and form checks then fail).
- Keep `client_max_body_size` equal to PHP's `post_max_size`.
- PHP-FPM must run with the extensions listed in the [requirements](https://github.com/Nolviko/nolviko#requirements).

## Checking the result

The installer's first screen asks the server over HTTP whether `storage/`, `config/` and `vendor/` can be
downloaded, and shows a warning if they can. After installation the admin area can repeat that check.

## How this is tested

Nolviko is installed through the browser installer on each server, and private paths, the PHP entry points, the
update recovery page and static files are checked over HTTP: Apache (folder and `public/` roots), nginx + PHP-FPM
with this example configuration, and LiteSpeed Enterprise and OpenLiteSpeed, each with the release ZIP as the
document root and with `public/` as the root.
