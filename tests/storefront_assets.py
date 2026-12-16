from pathlib import Path


def hollywool_perf_global_assets(root: Path) -> str:
    resources = root / "shopware/custom/plugins/HollywoolPerf/src/Resources"
    paths = (
        resources / "views/storefront/layout/meta.html.twig",
        resources / "app/storefront/src/scss/base.scss",
        resources / "app/storefront/src/main.js",
    )
    return "\n".join(path.read_text(encoding="utf-8") for path in paths)
