"""Read-only Cloudflare Analytics & Logs input for TRAFFIC COP.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""
from collections import Counter
import csv
import json
import os
from pathlib import Path
import urllib.request


def _int(val):
    try:
        return int(float(str(val).replace(",", "").strip()))
    except (ValueError, TypeError):
        return 0


def _merge_summary(acc, data):
    if not isinstance(data, dict):
        return
    # Direct summary shape: {"requests": ..., "visits": ..., "pageviews": ..., "countries": ..., "paths": ...}
    acc["requests"] += _int(data.get("requests") or data.get("total_requests"))
    acc["visits"] += _int(data.get("visits") or data.get("total_visits"))
    acc["pageviews"] += _int(data.get("pageviews") or data.get("pageViews"))

    countries = data.get("countries") or data.get("top_countries") or []
    if isinstance(countries, dict):
        for k, v in countries.items():
            acc["countries"][str(k)] += _int(v)
    elif isinstance(countries, list):
        for row in countries:
            if isinstance(row, dict):
                name = str(row.get("name") or row.get("country") or row.get("clientCountryName") or "").strip()
                if name:
                    acc["countries"][name] += _int(row.get("requests") or row.get("count") or row.get("visits"))

    paths = data.get("paths") or data.get("top_paths") or []
    if isinstance(paths, dict):
        for k, v in paths.items():
            acc["paths"][str(k)] += _int(v)
    elif isinstance(paths, list):
        for row in paths:
            if isinstance(row, dict):
                name = str(row.get("name") or row.get("path") or row.get("clientRequestPath") or "").strip()
                if name:
                    acc["paths"][name] += _int(row.get("requests") or row.get("count") or row.get("visits"))

    # Cloudflare GraphQL response shape: {"data": {"viewer": {"zones": [...]}}}
    zones = (((data.get("data") or {}).get("viewer") or {}).get("zones")) or []
    for zone in zones:
        if not isinstance(zone, dict):
            continue
        for group in zone.get("httpRequests1dGroups") or zone.get("httpRequestsAdaptiveGroups") or []:
            if not isinstance(group, dict):
                continue
            s = group.get("sum") or {}
            acc["requests"] += _int(s.get("requests") or group.get("count"))
            acc["pageviews"] += _int(s.get("pageViews"))
            acc["visits"] += _int((group.get("uniq") or {}).get("uniques") or s.get("visits"))
            for cmap in s.get("countryMap") or []:
                if isinstance(cmap, dict) and cmap.get("clientCountryName"):
                    acc["countries"][str(cmap["clientCountryName"])] += _int(cmap.get("requests"))
            dims = group.get("dimensions") or {}
            if dims.get("clientCountryName"):
                acc["countries"][str(dims["clientCountryName"])] += _int(group.get("count") or s.get("requests"))
            if dims.get("clientRequestPath"):
                acc["paths"][str(dims["clientRequestPath"])] += _int(group.get("count") or s.get("requests"))


def _read_csv(path, acc):
    with open(path, "r", encoding="utf-8-sig", errors="replace", newline="") as fh:
        reader = csv.DictReader(fh)
        for row in reader:
            norm = {str(k).strip().lower(): (v or "").strip() for k, v in row.items() if k is not None}
            reqs = _int(norm.get("requests") or norm.get("count"))
            visits = _int(norm.get("visits"))
            pvs = _int(norm.get("pageviews") or norm.get("page_views"))
            acc["requests"] += reqs
            acc["visits"] += visits
            acc["pageviews"] += pvs
            country = norm.get("country") or norm.get("clientcountryname") or ""
            if country:
                acc["countries"][country] += reqs or visits or 1
            rpath = norm.get("path") or norm.get("clientrequestpath") or ""
            if rpath:
                acc["paths"][rpath] += reqs or pvs or 1


def _read_ndjson_or_json(path, acc):
    raw = Path(path).read_text(encoding="utf-8-sig", errors="replace").strip()
    if not raw:
        return
    try:
        parsed = json.loads(raw)
        if isinstance(parsed, list):
            for item in parsed:
                _merge_summary(acc, item)
        else:
            _merge_summary(acc, parsed)
        return
    except json.JSONDecodeError:
        pass

    # NDJSON (Cloudflare Logpush / HTTP request lines)
    for line in raw.splitlines():
        line = line.strip()
        if not line:
            continue
        try:
            item = json.loads(line)
        except json.JSONDecodeError:
            continue
        if isinstance(item, dict) and ("ClientCountry" in item or "ClientRequestURI" in item or "ClientRequestPath" in item):
            acc["requests"] += 1
            c = str(item.get("ClientCountry") or "").strip()
            if c:
                acc["countries"][c] += 1
            p = str(item.get("ClientRequestPath") or item.get("ClientRequestURI") or "").strip()
            if p:
                acc["paths"][p] += 1
        else:
            _merge_summary(acc, item)


def fetch_cloudflare_zone(zone_id, since_iso, until_iso, token=None):
    """Read-only Cloudflare GraphQL query using token from env/vault only."""
    tok = (token or os.environ.get("CF_API_TOKEN") or "").strip()
    if not tok:
        raise ValueError("Cloudflare API token not found in environment (CF_API_TOKEN).")
    query = """
    query($zone: String!, $since: Date!, $until: Date!) {
      viewer {
        zones(filter: {zoneTag: $zone}) {
          httpRequests1dGroups(limit: 400, filter: {date_geq: $since, date_leq: $until}) {
            sum {
              requests
              pageViews
              countryMap { clientCountryName requests }
            }
            uniq { uniques }
          }
        }
      }
    }
    """
    body = json.dumps({
        "query": query,
        "variables": {"zone": zone_id, "since": since_iso[:10], "until": until_iso[:10]},
    }).encode("utf-8")
    req = urllib.request.Request(
        "https://api.cloudflare.com/client/v4/graphql",
        data=body,
        headers={"Authorization": f"Bearer {tok}", "Content-Type": "application/json"},
        method="POST",
    )
    with urllib.request.urlopen(req, timeout=20) as resp:
        return json.loads(resp.read().decode("utf-8"))


def load_cloudflare(files=(), zone_id="", since_iso="", until_iso="", token=None, limit=10):
    acc = {"requests": 0, "visits": 0, "pageviews": 0, "countries": Counter(), "paths": Counter(), "sources": 0}
    for path in files or ():
        p = Path(path)
        if not p.is_file():
            raise OSError(f"Cloudflare export file not found: {path}")
        if p.suffix.lower() == ".csv":
            _read_csv(p, acc)
        else:
            _read_ndjson_or_json(p, acc)
        acc["sources"] += 1
    if zone_id:
        data = fetch_cloudflare_zone(zone_id, since_iso, until_iso, token=token)
        _merge_summary(acc, data)
        acc["sources"] += 1
    if not acc["sources"]:
        return None
    total_c = sum(acc["countries"].values())
    spikes = [
        {"country": name, "requests": count, "share_percent": round(100 * count / max(total_c, 1), 1)}
        for name, count in acc["countries"].most_common(limit)
        if total_c >= 100 and count / total_c >= 0.15
    ]
    return {
        "sources": acc["sources"],
        "requests": acc["requests"],
        "visits": acc["visits"],
        "pageviews": acc["pageviews"],
        "top_countries": [{"name": k, "requests": v} for k, v in acc["countries"].most_common(limit)],
        "top_paths": [{"name": k, "requests": v} for k, v in acc["paths"].most_common(limit)],
        "country_spikes": spikes,
    }


# ===== SNAPSMACK EOF =====
