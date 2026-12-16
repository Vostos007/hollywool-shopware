"""Hollywool import / ops scripts package.

Used so that intra-package imports like `from scripts.import_brand_lib.importer
import run_import` resolve under both Pyright (static analysis) and the runtime
sys.path bootstrap performed by individual entry-point scripts.
"""
