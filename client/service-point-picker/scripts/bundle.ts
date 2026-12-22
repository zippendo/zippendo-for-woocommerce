/**
 * The storefront build both bundles share: this package's (`build.ts`, the WooCommerce and Magento copies) and
 * Shopify's theme build (`packages/shopify/theme/build.ts`). Each script is generated, never edited, and committed
 * where a platform serves it, so a `--check` run fails when a committed copy differs from a fresh build.
 *
 * Two steps because Bun's bundler does not lower syntax: tsc compiles to ES2019 (optional chaining and `??` become
 * conditionals older Safari can parse), then Bun bundles and minifies that output as it is. Bun's minifier names
 * symbols from the text of every module in the graph, dead code included, so a change to any module Shopify's
 * adapter imports (`src/index.ts` and what it reaches) rewrites the Shopify asset even when the cart never runs the
 * new code. The rule is no change in what the cart does, not identical bytes (README, "Build").
 */
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs"
import { tmpdir } from "node:os"
import { dirname, join, relative } from "node:path"
import type { BunPlugin } from "bun"

export interface TscProject {
  /** The tsconfig to compile; it sets the target and `rootDir`. */
  project: string
  /** Where its output goes, relative to the build's temporary directory. */
  outDir: string
}

export interface BundleEntry {
  /** The compiled entry module, relative to the build's temporary directory. */
  entry: string
  path: string
}

export interface GeneratedFile {
  path: string
  content: string
}

export interface BundleOptions {
  /** Compiled in order into one temporary directory. */
  projects: readonly TscProject[]
  entries: readonly BundleEntry[]
  banner: string
  /** Resolve plugins for imports the temporary directory cannot satisfy (it has no `node_modules`). */
  plugins?: (outDir: string) => BunPlugin[]
}

const tsc = ({ project, outDir }: TscProject, root: string): void => {
  const bin = join(dirname(Bun.resolveSync("typescript/package.json", import.meta.dir)), "bin/tsc")
  const { exitCode } = Bun.spawnSync([process.execPath, bin, "-p", project, "--outDir", join(root, outDir)], {
    stdout: "inherit",
    stderr: "inherit"
  })
  if (exitCode !== 0) throw new Error(`tsc exited with ${exitCode} for ${project}`)
}

/** Compiles `projects` and bundles each entry as a minified IIFE. */
export const compileAndBundle = async ({
  projects,
  entries,
  banner,
  plugins
}: BundleOptions): Promise<GeneratedFile[]> => {
  const outDir = mkdtempSync(join(tmpdir(), "zippendo-picker-"))
  try {
    for (const project of projects) tsc(project, outDir)
    return await Promise.all(
      entries.map(async ({ entry, path }) => {
        const result = await Bun.build({
          entrypoints: [join(outDir, entry)],
          target: "browser",
          format: "iife",
          minify: true,
          banner,
          plugins: plugins?.(outDir) ?? []
        })
        const [output] = result.outputs
        if (!result.success || !output) throw new AggregateError(result.logs, "bun build failed")
        return { path, content: await output.text() }
      })
    )
  } finally {
    rmSync(outDir, { recursive: true, force: true })
  }
}

export interface WriteOptions {
  check: boolean
  /** Paths are printed relative to this directory. */
  root: string
  /** The command that regenerates the files, for the out-of-date message. */
  command: string
}

/** Writes `files` (creating their directories), or with `check` reports each one that differs; false when any did. */
export const writeOrCheck = (files: readonly GeneratedFile[], { check, root, command }: WriteOptions): boolean => {
  let upToDate = true
  for (const { path, content } of files) {
    const shown = relative(root, path)
    if (!check) {
      mkdirSync(dirname(path), { recursive: true })
      writeFileSync(path, content)
      console.log(`Wrote ${shown} (${Buffer.byteLength(content)} bytes)`)
    } else if (!existsSync(path) || readFileSync(path, "utf8") !== content) {
      console.error(`${shown} is out of date: run \`${command}\` and commit it.`)
      upToDate = false
    }
  }
  return upToDate
}
