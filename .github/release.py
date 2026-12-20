"""Build an unsigned WISECP ZIP and manifest. This step never has access to a key."""
import hashlib
from pathlib import Path
import json
import re
import sys
import zipfile

module = Path("coremio/modules/Servers/WhiteLabelServices")
tag, commit, output = sys.argv[1:]
if not re.fullmatch(r"v(?:0|[1-9]\d{0,5})(?:\.(?:0|[1-9]\d{0,5})){2}", tag, re.ASCII) or not re.fullmatch("[a-f0-9]{40}",commit):
    sys.exit("Invalid release revision")
version = tag[1:]
allowed = sorted(line[2:] for line in Path(".gitignore").read_text().splitlines() if line.startswith("!/"+str(module)+"/"))
members = list(module.rglob("*"))
if (not 0 < len(allowed) <= 700 or any(p.is_symlink() for p in members + [module] + list(module.parents))
        or sorted(p.as_posix() for p in members if not p.is_dir()) != allowed
        or len(set(path.lower() for path in allowed)) != len(allowed)):
    sys.exit("Module tree differs from the reviewed list")
if not all(str(module/name) in allowed for name in ("config.php","src/Http.php","src/ReleaseCenter.php","src/ReleaseFeed.php",
        "WhiteLabelServices.php","bootstrap.php","hooks.php","AdminArea.php","pages/admin/home.php","cronjobs/Execute.php")):
    sys.exit("Required file missing")
if (re.findall(r"'version'\s*=>\s*'([^']+)'",(module/"config.php").read_text()) != [version]
        or re.findall(r"WhiteLabelServices-WISECP/([0-9.]+)",(module/"src/Http.php").read_text()) != [version]):
    sys.exit("The release tag must match the module and HTTP client versions")
secret = re.compile(rb'-----BEGIN [A-Z ]*PRIVATE KEY-----|/(?:root|home/[^/]+/public_html)/|(?:gh[pousr]_|github_pat_|xox[baprs]-|sk-(?:live-|proj-)?)[a-zA-Z0-9_-]{20,}|AKIA[A-Z0-9]{16}|(?:mysql|postgres|https?)://[^\s/:]+:[^\s/]+@',re.I)
dest = Path(output)
dest.mkdir(mode=0o700, exist_ok=False)
archive = dest/("WhiteLabelServices-WISECP-"+version+".zip")
total = 0
with zipfile.ZipFile(archive, "w", compression=zipfile.ZIP_DEFLATED) as z:
    for name in allowed:
        path = Path(name)
        relative = path.relative_to(module).as_posix()
        if (not path.is_file() or len(relative)>=240 or '..' in relative
                or not re.fullmatch(r'(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-][A-Za-z0-9_.-]*\.(?:php|css|js|svg)',relative)):
            sys.exit("Unexpected release path")
        data = path.read_bytes()
        total += len(data)
        if len(data)>2097152 or total>16777216 or secret.search(data):
            sys.exit("Review module content before release")
        entry = zipfile.ZipInfo(name,(2026,1,1,0,0,0))
        entry.create_system = 3
        entry.external_attr = 0o100644 << 16
        z.writestr(entry,data,compress_type=zipfile.ZIP_DEFLATED)
size = archive.stat().st_size
with zipfile.ZipFile(archive) as z:
    if size>8388608 or z.testzip() is not None or z.namelist()!=allowed or any(z.read(f)!=Path(f).read_bytes() for f in allowed):
        sys.exit("Invalid archive")
digest = hashlib.sha256(archive.read_bytes()).hexdigest()
(dest/(archive.name+".sha256")).write_text(digest+"  "+archive.name+"\n")
record = dict(schema=1,product="whitelabelservices/wisecp-reseller",version=version,commit=commit,
              filename=archive.name,size=size,sha256=digest,min_php="8.2.0",channel="stable")
(dest/"manifest.json").write_text(json.dumps(record,sort_keys=True,separators=(",",":"))+"\n")
print("Verified", len(allowed), "module files. SHA-256", digest)
