/**
 * Release packaging — staging copy, placeholder replacement, ZIP.
 * Single flavor: the self-updater ZIP, published as a GitHub release.
 */

import { dirname, join, relative, extname, resolve } from "node:path";
import {
  createWriteStream,
  existsSync,
  mkdirSync,
  cpSync,
  readdirSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from "node:fs";
import archiver from "archiver";
import { log } from "./consoleHelpers.mjs";
import {
  config,
  replacePatterns,
  copyRules,
  BINARY_EXTENSIONS,
  bundleName,
} from "./config.mjs";
import { writeFileAtomic } from "./tools.mjs";
import { spawnAsync } from "./spawnAsync.mjs";

const root = resolve(dirname(new URL(import.meta.url).pathname), "..");

/**
 * Walk a directory, pruning heavyweight excluded dirs (.git, node_modules,
 * .sass-cache) for speed; returns relative paths.
 *
 * @param {string} dir Absolute directory.
 * @param {string} base Base for relative paths.
 * @return {string[]} Relative file paths.
 */
const PRUNE = new Set([".git", "node_modules", ".sass-cache"]);
function walk(dir, base = dir) {
  const out = [];
  if (!existsSync(dir)) {
    return out;
  }
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    if (entry.isDirectory() && PRUNE.has(entry.name)) {
      continue;
    }
    const full = join(dir, entry.name);
    if (entry.isDirectory()) {
      out.push(...walk(full, base));
    } else {
      out.push(relative(base, full));
    }
  }
  return out;
}

/**
 * Apply the ordered copy rules to a relative path (first match wins, like grunt).
 *
 * @param {string} rel Relative file path (no leading ./).
 * @param {Array}  rules Ordered rules from copyRules().
 * @return {boolean} True when the file should be copied.
 */
function included(rel, rules) {
  for (const rule of rules) {
    const glob = new Bun.Glob(rule.glob);
    if (glob.match(rel)) {
      return rule.include;
    }
  }
  return false;
}

/**
 * Apply the placeholder replacement patterns to a text file.
 *
 * @param {string} file Destination file path.
 */
function replacePlaceholders(file) {
  const ext = extname(file).slice(1).toLowerCase();
  if (BINARY_EXTENSIONS.has(ext)) {
    return;
  }
  const patterns = replacePatterns();
  let content = readFileSync(file, "utf8");
  for (const { match, replace } of patterns) {
    content = content.replace(match, replace);
  }
  writeFileAtomic(file, content);
}

/**
 * Silently suppress direct directory access (WordPress standard guard file).
 */
const INDEX_GUARD = `<?php\n// Silence is golden.\n`;

/**
 * Ensure every directory under `dir` contains an index.php, creating any
 * that are missing. Runs on the staged release copy only — source trees
 * are never modified.
 *
 * @param {string}   dir      Staging directory to scan.
 * @param {Function} onCreated Called once per created file (counter).
 */
function addIndexGuards(dir, onCreated) {
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    if (!entry.isDirectory()) {
      continue;
    }
    const full = join(dir, entry.name);
    if (!existsSync(join(full, "index.php"))) {
      writeFileSync(join(full, "index.php"), INDEX_GUARD);
      onCreated();
    }
    addIndexGuards(full, onCreated);
  }
}

/**
 * Build the release ZIP.
 *
 * Zip name follows the WordPress.org downloads convention:
 * {name}.{version}.zip — versioned names keep every artifact immutable.
 */
export async function makeZip() {
  const versionDir = join(root, config.releaseDir, config.version);
  const stagingDir = join(versionDir, config.name);
  const zipPath = join(
    root,
    config.releaseDir,
    `${config.name}.${config.version}.zip`,
  );

  // Clean previous build of the SAME version only — other versions'
  // artifacts stay (immutable releases). Only the versioned ZIP is
  // removed; older {name}.{version}.zip files are never overwritten.
  rmSync(versionDir, { recursive: true, force: true });
  rmSync(zipPath, { force: true });

  // Copy files passing the ordered rules.
  const rules = copyRules();
  const files = walk(root).filter((rel) => included(rel, rules));
  if (!existsSync(join(root, `${config.name}.php`))) {
    log("makeZip — main plugin file not found, ZIP may be incomplete", "w");
  }
  mkdirSync(stagingDir, { recursive: true });
  for (const rel of files) {
    const dest = join(stagingDir, rel);
    mkdirSync(dirname(dest), { recursive: true });
    cpSync(join(root, rel), dest);
    replacePlaceholders(dest);
  }
  log(`makeZip — ${files.length} files staged`, "i");

  // Verify the staged tree contains no git/VCS artifacts — fail the
  // build on any leak (cross-platform-builds hygiene).
  const gitArtifacts = files.filter(
    (rel) =>
      rel.startsWith(".git/") ||
      rel.includes("/.git/") ||
      rel.endsWith("/.git") ||
      /(^|\/)\.git$/.test(rel) ||
      /(^|\/)\.git(ignore|attributes|modules)$/.test(rel) ||
      rel.startsWith(".github/") ||
      rel.startsWith("coverage/") ||
      rel.includes("/coverage/") ||
      /(^|\/)\.gitlab(-ci\.yml)?$/.test(rel) ||
      /(^|\/)\.gitea\//.test(rel) ||
      /(^|\/)\.bitbucket\//.test(rel) ||
      rel.endsWith(".orig") ||
      rel.endsWith(".rej"),
  );
  if (gitArtifacts.length > 0) {
    const err = new Error(
      `git artifacts in release: ${gitArtifacts.join(", ")}`,
    );
    err.friendly = true;
    throw err;
  }

  // Directory-browsing guard: every staged directory (including the
  // plugin root) gets an index.php.
  let guards = 0;
  const ensureGuard = (dir) => {
    const guard = join(dir, "index.php");
    if (!existsSync(guard)) {
      writeFileSync(guard, INDEX_GUARD);
      guards++;
    }
  };
  ensureGuard(stagingDir);
  addIndexGuards(stagingDir, () => guards++);
  if (guards > 0) {
    log(`makeZip — added ${guards} index.php guard(s)`, "i");
  }

  // Zip (level 9), wrapper folder {name}/ inside.
  await new Promise((resolveZip, rejectZip) => {
    const output = createWriteStream(zipPath);
    const archive = archiver("zip", { zlib: { level: 9 } });
    output.on("close", resolveZip);
    archive.on("warning", (err) => {
      if (err.code !== "ENOENT") {
        rejectZip(err);
      }
    });
    archive.on("error", rejectZip);
    archive.pipe(output);
    archive.directory(`${versionDir}/`, false);
    archive.finalize();
  });
  log(`makeZip — ZIP ready: ${relative(root, zipPath)}`, "s");
}
