STANLEY 0.7.15 browser evidence, Claude Code, 2026-12-09T17:45:51Z, branch claude/stanley-0715.
Site: tools/_build/render-geometry-fixtures.php output served by php -S with fixture-router.php, which adds the real other-side.css, ss-engine-crossover.css, ss-engine-consent.js and ss-engine-crossover.js from this tree.
Run: GEO_DIR=<fixtures> REPO_DIR=<repo> php -S 127.0.0.1:PORT fixture-router.php; NODE_PATH=tools/browser-tests/node_modules node walk-through.cjs http://127.0.0.1:PORT <out>
results.txt is the run's output (17 PASS). Fixture photographs are placeholders, so images show their alt text.
