# Byethost deploy files

`.htaccess` in this folder goes to the **root of `htdocs`** on the shared host, not to `public/`.
It is not the Laravel `.htaccess`; it is the file that fronts the document root.

What it does, in order:

- forces HTTPS;
- answers 404 for `.env`, `.git` and the app folders (`app`, `config`, `database`, `routes`, `storage`, `vendor`, ...);
- serves the built Flutter web apps at `/rider/` and `/driver/`, and the admin SPA at `/admin`, straight from `public/`;
- **serves `/terms`, `/privacy`, `/cancellation` and `/join` from `public/<name>/index.html`**. Those pages have no Laravel route, so if this rule is dropped or reordered behind the catch-all they stop resolving;
- sends everything else into `public/`, so Laravel answers it. That includes `/` (which `routes/web.php` answers with `public/landing.html`) and the catch-all that keeps unknown paths on the SPA.

Deploy: upload this file to `htdocs/.htaccess` after the code upload. Keep the rule order; the rider/driver/admin and terms rules must stay above the catch-all.
