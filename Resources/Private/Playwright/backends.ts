import type { Typo3Backends } from './typo3';

/**
 * TYPO3 backends the docshots log in to – created by "typo3 docshots:init", yours to edit
 * (init never overwrites this file).
 *
 * All of them are logged in once before a run (typo3.setup.ts), the sessions are reused.
 * Usage in steps: Angenommen ich bin im TYPO3-Backend angemeldet als "kv-redaktion"
 * No real passwords in the repo – only the name of the variable (CI variable / local .env).
 */
export const backends: Typo3Backends = {
  // the docshot instance of "typo3 docshots:materialize" – user and password come from the lock file / DOCSHOTS_BE_PASSWORD
  // warmup: optional shell command run before the login, e.g. 'ddev exec vendor/bin/typo3 cache:warmup'
  docshots: { fromLock: true },

  // 'kv-redaktion': { url: 'https://kv-muster.example.org/typo3/', username: 'redakteur', passwordEnv: 'DOCSHOT_PW_KV_REDAKTION' },
};
