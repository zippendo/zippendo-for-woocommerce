/**
 * Builds the browser bundle the WooCommerce plugin and the Magento module serve (`bun run build`): the inline mount on
 * `window.ZippendoServicePointPicker` (`src/global.ts`), its map, and the stylesheet. It writes `dist/` and the
 * copies each platform ships; `--check` (`bun run check`, part of `lint`) fails instead when a committed copy differs
 * from a fresh build. The copies are generated: edit `src`, never them. Shopify builds its own bundle from the same
 * sources (`packages/shopify/theme/build.ts`).
 */
import { readFileSync } from "node:fs"
import { basename, join } from "node:path"
import { compileAndBundle, type GeneratedFile, writeOrCheck } from "./scripts/bundle"

const PACKAGE_DIR = import.meta.dir
const REPO_DIR = join(PACKAGE_DIR, "../..")
const DIST_DIR = join(PACKAGE_DIR, "dist")
// The copies ship in public packages, so the banner names no path of this repository.
const BANNER = "/* Zippendo service point picker, generated from its sources. Do not edit. */"

/** Where each platform serves the files from, relative to the repository. */
const PLATFORMS: readonly { scripts: string; stylesheets: string }[] = [
  {
    scripts: "apps/woocommerce-plugin/zippendo-for-woocommerce/assets/service-point-picker",
    stylesheets: "apps/woocommerce-plugin/zippendo-for-woocommerce/assets/service-point-picker"
  },
  {
    scripts: "apps/magento-module/src/view/frontend/web/js",
    stylesheets: "apps/magento-module/src/view/frontend/web/css"
  }
]

const scripts = await compileAndBundle({
  projects: [{ project: join(PACKAGE_DIR, "tsconfig.build.json"), outDir: "." }],
  entries: [
    { entry: "global.js", path: join(DIST_DIR, "service-point-picker.js") },
    { entry: "map/index.js", path: join(DIST_DIR, "service-point-picker-map.js") }
  ],
  banner: BANNER
})
const source = (file: string): string => readFileSync(join(PACKAGE_DIR, "src", file), "utf8")
const stylesheet: GeneratedFile = {
  path: join(DIST_DIR, "service-point-picker.css"),
  content: `${BANNER}\n${source("picker.css")}\n${source("inline.css")}`
}

const copyInto = (directory: string, { path, content }: GeneratedFile): GeneratedFile => ({
  path: join(REPO_DIR, directory, basename(path)),
  content
})
const copies = PLATFORMS.flatMap((platform) => [
  ...scripts.map((script) => copyInto(platform.scripts, script)),
  copyInto(platform.stylesheets, stylesheet)
])

const check = process.argv.includes("--check")
// dist/ is not committed, so a check compares the platform copies only.
const files = check ? copies : [...scripts, stylesheet, ...copies]
const command = "bun run --cwd packages/service-point-picker build"
if (!writeOrCheck(files, { check, root: REPO_DIR, command })) process.exitCode = 1
