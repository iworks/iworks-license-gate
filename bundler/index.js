#!/usr/bin/env bun
/**
 * Bundler entry point — replaces the old Grunt pipeline.
 *
 * Modes:
 *   dev (default) — watcher, compile on change (no ZIP, no i18n)
 *   compile       — one-shot asset compile (old `grunt` default task)
 *   build         — production build + .mo → release/{name}.zip
 *   make-pot      — translations only (.pot + .po update)
 *   update-libs   — git pull on the vendored iWorks libraries (submodules)
 *   install-libs  — git submodule add for iWorks libs: <https|git> <option|rate|all>
 *   check         — coding standards (WPCS via phpcs + phpcs.xml.dist)
 *   test          — PHPUnit (tests/php/phpunit.xml)
 */

import { dirname, join, resolve } from "node:path";
import { tmpdir } from "node:os";
import {
  existsSync,
  watch,
  writeFileSync,
  copyFileSync,
  mkdirSync,
} from "node:fs";
import { executionTime, log } from "./consoleHelpers.mjs";
import { ProgressBar } from "./progressBar.mjs";
import { spawnAsync } from "./spawnAsync.mjs";
import { config } from "./config.mjs";
import {
  buildCSS,
  buildJS,
  formatSources,
  cleanCompiled,
} from "./pipelines.mjs";
import { prettierFile } from "./tools.mjs";
import { makeZip } from "./makeZip.mjs";
import { makePot } from "./makePot.mjs";

const root = resolve(dirname(new URL(import.meta.url).pathname), "..");

/**
 * Friendly error printer — one-liners, no stack traces.
 *
 * @param {*} error Thrown error.
 */
function printError(error) {
  const message = error?.friendly
    ? error.message
    : error?.stack || String(error);
  log(message, "e");
}

/**
 * One-shot asset compile (CSS + JS).
 *
 * @param {object} options
 * @param {boolean} options.maps Write source maps.
 * @param {boolean} options.strip Strip sourceMappingURL comments.
 * @param {boolean} options.format Run the prettier pass first.
 */
async function compileAssets({
  maps = false,
  strip = true,
  format = false,
} = {}) {
  if (format) {
    await formatSources();
  }
  await buildCSS({ maps, strip });
  await buildJS();
}

/**
 * Production build — release ZIP with .mo. Unit tests run first: a red
 * suite must block the release before anything is compiled or zipped.
 */
async function build() {
  const start = Date.now();
  try {
    const steps = 8;
    const bar = new ProgressBar(steps);
    bar.tick("tests");
    await runPhpUnit({ step: true });
    bar.tick("clean");
    await cleanCompiled();
    bar.tick("prettier");
    await formatSources();
    bar.tick("css");
    await buildCSS({ maps: false, strip: true });
    bar.tick("js");
    await buildJS();
    bar.tick("i18n");
    await makePot(true);
    bar.tick("zip");
    await makeZip();
    syncClient();
    bar.tick("done");
    log(`BUILD OK in ${((Date.now() - start) / 1000).toFixed(2)}s`, "s");
  } catch (error) {
    log("BUILD FAILED", "e");
    printError(error);
    process.exit(1);
  }
}

/**
 * Copy the client library to local host plugins (dev convenience).
 *
 * Targets are absolute paths in config.clientSyncTargets; missing
 * targets are skipped silently so the sync works on any machine.
 */
function syncClient() {
  const source = join(
    root,
    "assets/license-gate-client/class-iworks-license-gate-client.php",
  );
  if (!existsSync(source)) {
    return;
  }
  let copied = 0;
  for (const target of config.clientSyncTargets || []) {
    // Skip silently when the host plugin is not installed (the plugin
    // root is two levels above the client file).
    if (!existsSync(resolve(dirname(target), "..", ".."))) {
      continue;
    }
    mkdirSync(dirname(target), { recursive: true });
    copyFileSync(source, target);
    copied++;
  }
  if (copied > 0) {
    log(`client library synced to ${copied} host plugin(s)`, "i");
  }
}

/**
 * Dev watcher — compile changed assets, no ZIP, no i18n.
 */
function dev() {
  const exitAfterMs = Bun.env.DEV_EXIT_AFTER_MS || "";
  if (exitAfterMs) {
    setTimeout(() => {
      log(`dev — exiting after ${exitAfterMs} ms (DEV_EXIT_AFTER_MS)`, "i");
      process.exit(0);
    }, Number(exitAfterMs));
  }
  log(
    "dev — watching for changes (no auto browser reload, refresh manually)",
    "i",
  );

  let timer = null;
  const queue = new Set();

  const processQueue = async () => {
    timer = null;
    const changed = [...queue];
    queue.clear();
    const scss = changed.some((f) => f.endsWith(".scss"));
    const js = changed.some(
      (f) => f.startsWith("assets/scripts/src/") && f.endsWith(".js"),
    );
    const client = changed.includes(
      "assets/license-gate-client/class-iworks-license-gate-client.php",
    );
    if (!scss && !js && !client) {
      return;
    }
    if (client) {
      syncClient();
    }
    try {
      if (js) {
        for (const file of changed.filter(
          (f) => f.startsWith("assets/scripts/src/") && f.endsWith(".js"),
        )) {
          await prettierFile(join(root, file));
        }
      }
      await compileAssets({ maps: true, strip: false });
      log(`dev — rebuilt (${changed.length} changed)`, "s");
    } catch (error) {
      printError(error);
    }
  };

  watch(root, { recursive: true }, (event, filename) => {
    if (!filename) {
      return;
    }
    const rel = filename.replace(/\\/g, "/");
    const relevant =
      (rel.startsWith("assets/sass/") && rel.endsWith(".scss")) ||
      (rel.startsWith("assets/scripts/src/") && rel.endsWith(".js")) ||
      rel === "assets/license-gate-client/class-iworks-license-gate-client.php";
    if (!relevant) {
      return;
    }
    queue.add(rel);
    if (!timer) {
      timer = setTimeout(processQueue, 200);
    }
  });
}

/**
 * Update vendored iWorks libraries (git submodules).
 */
async function updateLibs() {
  const libs = [
    ["includes/iworks/options", "iWorks Options"],
    ["includes/iworks/rate", "iWorks Rate"],
  ];
  let failed = 0;
  for (const [dir, label] of libs) {
    if (!existsSync(join(root, dir))) {
      log(`${label} — ${dir} not found, skipped (git submodule add?)`, "w");
      continue;
    }
    const result = await spawnAsync("git", ["pull"], `git pull ${dir}`, false);
    if (result.stdout.trim()) {
      console.log(result.stdout.trim());
    }
    if (result.code !== 0) {
      failed++;
    }
  }
  if (failed) {
    const err = new Error(`${failed} library update(s) failed`);
    err.friendly = true;
    throw err;
  }
  log("update-libs — all iWorks libraries updated", "s");
}

/**
 * Install vendored iWorks libraries as git submodules.
 *
 * Usage: bun run install-libs <https|git> <option|rate|all>
 *
 * @param {string[]} args [protocol, module].
 */
function installLibsUsage() {
  log("Usage: bun run install-libs <https|git> <option|rate|all>", "e");
  process.exit(1);
}

async function installLibs(args) {
  const [protocol, module] = args || [];
  if (!protocol || !module) {
    installLibsUsage();
  }
  if (!["https", "git"].includes(protocol)) {
    log(`Invalid protocol "${protocol}". Use https or git.`, "e");
    installLibsUsage();
  }
  if (!["option", "rate", "all"].includes(module)) {
    log(`Invalid module "${module}". Use option, rate or all.`, "e");
    installLibsUsage();
  }
  const repos = {
    option: {
      repo: "iworks/wordpress-options-class.git",
      path: "includes/iworks/options",
      label: "iWorks Options",
    },
    rate: {
      repo: "iworks/iworks-rate.git",
      path: "includes/iworks/rate",
      label: "iWorks Rate",
    },
  };
  const targets = module === "all" ? Object.values(repos) : [repos[module]];
  const url = (repo) =>
    (protocol === "https" ? "https://github.com/" : "git@github.com:") + repo;
  let failed = 0;
  for (const { repo, path, label } of targets) {
    // An empty placeholder dir (fresh clone of a repo with registered
    // submodules) does not count as installed — only a real checkout does.
    if (existsSync(join(root, path, ".git"))) {
      log(`${label} — ${path} already exists, skipped`, "w");
      continue;
    }
    log(`${label} — git submodule add ${url(repo)} ${path}`, "i");
    const result = await spawnAsync(
      "git",
      // --force reuses an existing local .git dir and recovers a
      // half-registered state (.gitmodules entry without a working dir).
      ["submodule", "add", "--force", url(repo), path],
      `git submodule add ${path}`,
      false,
    );
    if (result.stdout.trim()) {
      console.log(result.stdout.trim());
    }
    if (result.code !== 0) {
      failed++;
    }
  }
  if (failed) {
    const err = new Error(`${failed} submodule install(s) failed`);
    err.friendly = true;
    throw err;
  }
  log("install-libs — done. Next: bun install && bun run build", "s");
}

/**
 * Coding standards check (WPCS via phpcs + phpcs.xml.dist).
 */
async function check() {
  // phpcs may be a global composer binary, not on PATH.
  const candidates = [
    "phpcs",
    join(process.env.HOME || "", ".config/composer/vendor/bin/phpcs"),
  ];
  let phpcs = null;
  for (const candidate of candidates) {
    if (candidate.includes("/") === false || existsSync(candidate)) {
      phpcs = candidate;
      break;
    }
  }
  if (!phpcs) {
    const err = new Error(
      "phpcs not found. Install it: composer global require wp-coding-standards/wpcs dealerdirect/phpcodesniffer-composer-installer",
    );
    err.friendly = true;
    throw err;
  }
  const result = await spawnAsync(phpcs, ["--report=full"], "phpcs", false);
  // Full report to console + plain-text log file (gitignored, never shipped).
  const output = result.stdout.trim();
  if (output) {
    console.log(output);
  }
  writeFileSync(join(root, "plugin-check.log"), `${output}\n`);
  log("check — full report written to plugin-check.log", "i");
  if (result.code !== 0) {
    log(`phpcs found violations (exit ${result.code})`, "e");
    process.exit(result.code);
  }
  log("check — WPCS passed", "s");
}

/**
 * Locate the phpunit binary: composer vendor first, then global.
 *
 * @return {string} Binary path or plain command name.
 */
function phpunitBinary() {
  const local = join(root, "vendor/bin/phpunit");
  if (existsSync(local)) {
    return local;
  }
  return "phpunit";
}

/**
 * Is a WordPress test environment available?
 *
 * Mirrors the fallback in tests/php/bootstrap.php: WP_TESTS_DIR or
 * <tmp>/wordpress-tests-lib. Without it the suite cannot run, so the
 * build step skips instead of failing machines without the env.
 *
 * @return {boolean}
 */
function wpTestEnvAvailable() {
  const dir = Bun.env.WP_TESTS_DIR || join(tmpdir(), "wordpress-tests-lib");
  return existsSync(join(dir, "includes", "functions.php"));
}

/**
 * Is a code coverage driver (Xdebug or PCOV) loaded?
 *
 * @return {boolean}
 */
function coverageDriverAvailable() {
  const result = Bun.spawnSync(["php", "-m"]);
  const modules = result.stdout.toString();
  return /(^|\n)(xdebug|pcov)(\n|$)/.test(modules);
}

/**
 * Run the PHPUnit suite. Shared by `bun run test`, `bun run coverage`
 * and the first step of `bun run build`.
 *
 * @param {object}  options
 * @param {boolean} options.step When true (build step): skip gracefully
 *   without a test environment, throw on failure.
 * @param {boolean} options.coverage When true: require a coverage driver
 *   and add the text + HTML report flags.
 * @return {Promise<void>}
 */
async function runPhpUnit({ step = false, coverage = false } = {}) {
  const phpunit = phpunitBinary();
  if (step && !wpTestEnvAvailable()) {
    log("tests — skipped, no WordPress test environment (WP_TESTS_DIR)", "w");
    return;
  }
  if (coverage && !coverageDriverAvailable()) {
    log(
      "coverage — no coverage driver (Xdebug or PCOV) loaded; install one, e.g. apt install php-pcov",
      "e",
    );
    process.exit(1);
  }
  const result = await spawnAsync(
    phpunit,
    [
      "--configuration",
      "tests/php/phpunit.xml",
      // PHPUnit 12.5.5x runs zero tests when a coverage report is
      // requested without a driver, so disable coverage locally
      // when neither Xdebug nor PCOV is loaded.
      ...(coverageDriverAvailable() ? [] : ["--no-coverage"]),
      ...(coverage
        ? ["--coverage-text", "--coverage-html", "coverage/html"]
        : []),
      // Standalone `test` shows readable titles; the build step keeps
      // compact dot progress.
      ...(step ? [] : ["--testdox"]),
      "--colors=always",
    ],
    "PHPUnit",
    false,
  );
  if (result.stdout.trim()) {
    console.log(result.stdout.trim());
  }
  if (result.code !== 0) {
    log(
      "If phpunit is not installed, run composer install or set up a WordPress test environment (see README.md).",
      "w",
    );
    if (step) {
      throw new Error(`PHPUnit failed with code ${result.code}`);
    }
    process.exit(result.code);
  }
  if (coverage) {
    log("coverage — text report above, HTML in coverage/html/", "i");
  } else {
    log("PHPUnit passed", "s");
  }
}

/**
 * PHPUnit (grunt `test` parity, jshint dropped).
 */
async function test() {
  await runPhpUnit();
}

/**
 * PHPUnit with a coverage report (text + coverage/html/).
 */
async function coverage() {
  await runPhpUnit({ coverage: true });
}

// ─── Mode dispatch ────────────────────────────────────────────────────────────

const mode = process.argv[2] || "dev";

const modes = {
  dev: () => dev(),
  compile: () =>
    executionTime("compile", () =>
      compileAssets({ maps: true, strip: false, format: false }),
    ),
  build: () => build(),
  "make-pot": () => executionTime("make-pot", () => makePot(false)),
  "update-libs": () => executionTime("update-libs", () => updateLibs()),
  "install-libs": () => installLibs(process.argv.slice(3)),
  check: () => check(),
  test: () => test(),
  coverage: () => coverage(),
  "sync-client": () => executionTime("sync-client", () => syncClient()),
};

if (!modes[mode]) {
  log(
    `Unknown mode "${mode}". Available: ${Object.keys(modes).join(", ")}`,
    "e",
  );
  process.exit(1);
}

try {
  await modes[mode]();
} catch (error) {
  printError(error);
  process.exit(1);
}
