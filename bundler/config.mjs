/**
 * Central build configuration — paths, names, placeholder patterns.
 * Everything is derived from package.json so the bundler survives renaming
 * by assets/bin/wp-plugin-create.sh.
 */

import { readFileSync } from "node:fs";

export const pkg = JSON.parse(readFileSync("package.json", "utf8"));

export const config = {
    // Plugin identity (single source of truth: package.json).
    name: pkg.name,
    title: pkg.title,
    version: pkg.version,
    license: pkg.license,
    website: pkg.repository?.website || "",
    author: pkg.contributors?.[0] || {},

    // Sources.
    sassDir: "assets/sass",
    jsSrcDir: "assets/scripts/src",

    // Outputs (paths the PHP code enqueues — never change them).
    stylesDir: "assets/styles",
    scriptsDir: "assets/scripts",

    // i18n.
    languagesDir: "languages",
    textdomain: pkg.name,

    // Release.
    releaseDir: "release",
    buildTimestamp: Date.now(),
    buildTime: new Date().toISOString(),
    buildYear: new Date().getFullYear(),

    // wp-cli.phar (downloaded by `postinstall`).
    wpCli: "wp-cli.phar",

    // Local host plugins receiving the client library after a change
    // (absolute paths; missing targets are skipped silently).
    clientSyncTargets: [
        "/var/virtuals/wordpress/wp-content/plugins/iworks-test-plugin/inc/class-iworks-license-gate-client.php",
        "/var/virtuals/wordpress/wp-content/plugins/omnibus-dev/includes/iworks/class-iworks-license-gate-client.php",
        "/var/virtuals/wordpress/wp-content/plugins/disable-purchasing-for-woo/includes/iworks/class-iworks-license-gate-client.php",
    ],
};

/**
 * File name of a built bundle, e.g. "iworks-license-gate-admin".
 *
 * @param {string} variant "admin" or "frontend".
 * @return {string}
 */
export function bundleName(variant) {
    return `${config.name}-${variant}`;
}

/**
 * Grunt-parity replacement patterns, applied to the release copies only.
 * `2026` is intentionally NOT here — the scaffolding script bakes it in.
 *
 * @return {Array<{match: RegExp, replace: string}>}
 */
export function replacePatterns() {
    const {
        name,
        title,
        tagline,
        description,
        uri,
        tags = [],
        requires = {},
        tested = {},
    } = pkg;
    return [
        { match: /AUTHOR_NAME/g, replace: config.author.name || "" },
        { match: /AUTHOR_URI/g, replace: config.author.uri || "" },
        { match: /AUTHOR_URL/g, replace: config.author.uri || "" },
        { match: /BUILDTIMESTAMP/g, replace: String(config.buildTimestamp) },
        { match: /BUILDTIME/g, replace: config.buildTime },
        { match: /IWORKS_RATE_TEXTDOMAIN/g, replace: name },
        { match: /IWORKS_OPTIONS_TEXTDOMAIN/g, replace: name },
        { match: /PLUGIN_DESCRIPTION/g, replace: description || "" },
        { match: /PLUGIN_GITHUB_WEBSITE/g, replace: config.website },
        { match: /PLUGIN_NAME/g, replace: name },
        { match: /PLUGIN_REQUIRES_PHP/g, replace: requires.PHP || "" },
        {
            match: /PLUGIN_REQUIRES_WORDPRESS/g,
            replace: requires.WordPress || "",
        },
        { match: /PLUGIN_TESTED_WORDPRESS/g, replace: tested.WordPress || "" },
        { match: /PLUGIN_TAGLINE/g, replace: tagline || "" },
        { match: /PLUGIN_TAGS/g, replace: tags.join(", ") },
        { match: /PLUGIN_TILL_YEAR/g, replace: String(config.buildYear) },
        { match: /PLUGIN_TITLE/g, replace: title || "" },
        { match: /PLUGIN_URI/g, replace: uri || "" },
        { match: /PLUGIN_URL/g, replace: uri || "" },
        { match: /PLUGIN_VERSION/g, replace: config.version },
        { match: /^Version: .*$/m, replace: `Version: ${config.version}` },
    ];
}

/**
 * Extensions never text-processed during the release replacement.
 */
export const BINARY_EXTENSIONS = new Set([
    "png",
    "jpg",
    "jpeg",
    "gif",
    "svg",
    "webp",
    "avif",
    "ico",
    "woff",
    "woff2",
    "ttf",
    "eot",
    "otf",
    "mo",
    "map",
    "zip",
    "phar",
]);

/**
 * Ordered copy rules for the release ZIP (grunt-parity, first match wins).
 *
 * @return {Array<{glob: string, include: boolean}>}
 */
export function copyRules() {
    const base = [
        // Build tooling and repo meta never ship.
        { glob: "**/.git/**", include: false },
        { glob: "**/.git", include: false },
        { glob: "**/.gitignore", include: false },
        { glob: "**/.gitattributes", include: false },
        { glob: "**/.gitmodules", include: false },
        { glob: "**/.github/**", include: false },
        { glob: "**/.gitlab-ci.yml", include: false },
        { glob: "**/.gitea/**", include: false },
        { glob: "**/.bitbucket/**", include: false },
        { glob: "**/*.orig", include: false },
        { glob: "**/*.rej", include: false },
        { glob: "**/.DS_Store", include: false },
        { glob: ".playwright-mcp/**", include: false },
        { glob: ".gitignore", include: false },
        { glob: "plugin-check.log", include: false },
        { glob: "phpcs.xml.dist", include: false },
        { glob: ".env*", include: false },
        { glob: ".editorconfig", include: false },
        { glob: ".opencode/**", include: false },
        { glob: "bundler/**", include: false },
        { glob: "**/Gruntfile.js", include: false },
        { glob: "bun.lock", include: false },
        { glob: "bun.lockb", include: false },
        { glob: "wp-cli.phar", include: false },
        { glob: "**/node_modules/**", include: false },
        { glob: "vendor/**", include: false },
        { glob: "composer.json", include: false },
        { glob: "composer.lock", include: false },
        { glob: "package-lock.json", include: false },
        { glob: "package.json", include: false },
        { glob: "**/package.json", include: false },
        { glob: "postcss.config.js", include: false },
        { glob: "webpack.config.js", include: false },
        { glob: "release/**", include: false },
        { glob: ".sass-cache/**", include: false },
        { glob: "**/tests/**", include: false },
        { glob: "LICENSE", include: false },
        { glob: "**/LICENSE", include: false },
        { glob: "**/*.map", include: false },
        { glob: "**/README.md", include: false },
        { glob: "README.md", include: false },
        { glob: "contributing.md", include: false },
        { glob: "AGENTS.md", include: false },
        { glob: "ROADMAP.md", include: false },
        { glob: "**/CHANGELOG.md", include: false },
        { glob: "assets/sass/**", include: false },
        { glob: "assets/scripts/src/**", include: false },
        { glob: "assets/license-gate-client/**", include: false },
        { glob: "**/bitbucket-pipelines.yml", include: false },
        { glob: "**/css/less/**", include: false },
        { glob: "**/css/sass/**", include: false },
        { glob: "**/css/src/**", include: false },
        { glob: "**/img/src/**", include: false },
        { glob: "**/js/src/**", include: false },
        { glob: "includes/pro/**", include: false },
    ];
    // The catch-all include must come LAST (first match wins, like grunt).
    return [
        ...base,
        { glob: "readme.txt", include: false },
        { glob: "**/*", include: true },
    ];
}
