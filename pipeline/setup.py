"""`ddev ft setup`: install the SQLite check site and link the smoke module."""

import os
import secrets
import shutil
import subprocess

from .paths import BASE_DB, CACHE, PLAYGROUND_MODULE, ROOT, SETTINGS, SMOKE_MODULE, WEB

SETTINGS_OVERRIDES = """
// Fine-tune pipeline: each check runs on its own copy of the database and can
// load a candidate services.yml after all module service files.
if ($ft_db = getenv('FT_SQLITE')) {
  $databases['default']['default']['database'] = $ft_db;
}
if ($ft_services = getenv('FT_EXTRA_SERVICES')) {
  $settings['container_yamls'][] = $ft_services;
}
"""

MODULES = ["ft_smoke", "node", "taxonomy"]
# For `ddev ft refactor` on the playground's classes; not used by the evals.
PLAYGROUND = "di_playground"


def drush(*args):
    subprocess.run([str(ROOT / "vendor" / "bin" / "drush"), *args], cwd=ROOT, check=True)


def run(args):
    if not (ROOT / "vendor" / "autoload.php").is_file():
        raise SystemExit("vendor/ is missing: run `ddev composer install` first.")
    for d in ("context", "phpstan", "trainer-home", "huggingface", "triton"):
        (CACHE / d).mkdir(parents=True, exist_ok=True)

    for name, source in (("ft_smoke", SMOKE_MODULE), (PLAYGROUND, PLAYGROUND_MODULE)):
        link = WEB / "modules" / "custom" / name
        link.parent.mkdir(parents=True, exist_ok=True)
        if not link.exists():
            link.symlink_to(os.path.relpath(source, link.parent))

    if BASE_DB.is_file() and not getattr(args, "reinstall", False):
        drush("pm:install", "-y", PLAYGROUND)
        print("✓ Check site already installed (use --reinstall to start over); playground module enabled.")
        return
    site = SETTINGS.parent
    site.chmod(0o755)
    for path in (SETTINGS, BASE_DB):
        if path.exists():
            path.chmod(0o644)
            path.unlink()
    shutil.rmtree(CACHE / "context", ignore_errors=True)
    (CACHE / "context").mkdir(parents=True, exist_ok=True)
    drush("site:install", "minimal", "-y", "--site-name=ft-check",
          "--db-url=sqlite://localhost/sites/default/files/.ht.sqlite",
          f"--account-pass={secrets.token_urlsafe(16)}")
    SETTINGS.chmod(0o644)
    with SETTINGS.open("a") as f:
        f.write(SETTINGS_OVERRIDES)
    drush("pm:install", "-y", *MODULES, PLAYGROUND)
    drush("cache:rebuild")
    print(f"✓ Check site installed at {BASE_DB.relative_to(ROOT)} with modules: {', '.join(MODULES)}")
