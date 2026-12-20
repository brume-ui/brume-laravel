import { test } from 'node:test'
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { mkdirSync, writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('../../', import.meta.url))
const out = root + 'build/pgsql-test'
mkdirSync(out, {recursive: true})
const env = { ...process.env, BRUME_TEST_DB:'pgsql', TEST_TOKEN:'pg15',
  DB_HOST:'127.0.0.1', DB_PORT:'55468', DB_DATABASE:'brume_test15',
  DB_USERNAME:'brume15', DB_PASSWORD:'local-ephemeral15', COMPOSER_DISABLE_NETWORK:'1' }
delete env.DB_URL
delete env.DATABASE_URL
function run(name, cmd, args) {
  const result = spawnSync(cmd, args, {cwd:root, env, encoding:'utf8', maxBuffer:64*1024*1024})
  if (result.error) throw result.error
  const log = result.stdout + result.stderr
  writeFileSync(out+'/'+name+'.log', log)
  assert.equal(result.status, 0, log.slice(-1800))
  return log.trim()
}

test('Laravel with isolated PostgreSQL', async t => {
  const db = run('version', 'php', ['-r', `
    $db = new PDO("pgsql:host=127.0.0.1;port=55468;dbname=brume_test15", "brume15", getenv("DB_PASSWORD"));
    echo $db->query("select current_database() || '/' || current_user || '/' || current_setting('server_version')")->fetchColumn();
  `])
  assert.match(db, /^brume_test15\/brume15\/16\./)
  t.diagnostic(db)
  const suites = [
    ['filters', ['tests/Feature/Grid/FilterDriverTest.php', '--stop-on-failure']],
    ['workbench', ['tests/Feature/Workbench/PromotionResourceTest.php', 'tests/Feature/Workbench/ShowcaseMigrationTest.php']],
    ['transactions', ['tests/Feature/Form/ActionInputTest.php', 'tests/Feature/Menu/MenuBuilderTest.php']],
    ['full', []]
  ]
  for (const [name, args] of suites) {
    const log = run(name, 'vendor/bin/pest', [...args,'--compact','--colors=never','--log-events-text',out+'/'+name+'.events','--log-junit',out+'/'+name+'.xml'])
    assert.match(log, /[1-9]\d* passed/)
    t.diagnostic(log.split('\n').slice(-2).join(' '))
  }
})
