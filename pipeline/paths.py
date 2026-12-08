"""Project paths. Everything runs from the project root inside the DDEV web container."""

from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
WEB = ROOT / "web"
CACHE = ROOT / ".cache"
DATA = ROOT / "data"
RUNS = ROOT / "runs"
SMOKE_MODULE = ROOT / "smoke" / "module" / "ft_smoke"
BASE_DB = WEB / "sites" / "default" / "files" / ".ht.sqlite"
SETTINGS = WEB / "sites" / "default" / "settings.php"
