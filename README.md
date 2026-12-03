# Plánovač úloh s distribuovaným mutexem

Řešení úkolu z výběrového řízení: rozhraní pro plánovač úloh (Scheduler) a mutex nezávislá na frameworku, funkční implementace nad Laravelem 13 a vlastní mutex nad MySQL a Redisem místo laravelového. Kód, identifikátory a commity jsou anglicky, tento dokument je česky. Podrobný návrh v angličtině je v [docs/superpowers/specs/2026-12-03-scheduler-mutex-design.md](docs/superpowers/specs/2026-12-03-scheduler-mutex-design.md); kde se od něj kód liší, platí kód a tento README.

## Obsah

1. [O čem to je](#1-o-čem-to-je)
2. [Rychlý start](#2-rychlý-start)
3. [Architektura](#3-architektura)
4. [Rozhraní](#4-rozhraní)
5. [Rozhodnutí a alternativy](#5-rozhodnutí-a-alternativy)
6. [Proč je Laravel mutex nespolehlivý a co dělá vlastní mutex jinak](#6-proč-je-laravel-mutex-nespolehlivý-a-co-dělá-vlastní-mutex-jinak)
7. [Přechod na crunz](#7-přechod-na-crunz)
8. [Shell příkazy (crony) v produkci](#8-shell-příkazy-crony-v-produkci)
9. [Předpoklady](#9-předpoklady)
10. [Známá omezení](#10-známá-omezení)
11. [Provoz](#11-provoz)
12. [Otázky pro vývojáře](#12-otázky-pro-vývojáře)
13. [Kvalita](#13-kvalita)
14. [Použití AI](#14-použití-ai)

Pojmy používané v textu:

- **úloha** (`ScheduledTask`) – identifikátor, crontab výraz, třída jobu, časové pásmo a příznak zákazu překryvu;
- **job** (`Job`) – PHP třída, která vykonává vlastní práci;
- **slot** (`ScheduledSlot`) – minuta v UTC, pro kterou se úloha spouští (např. `2026-12-03T08:00Z`);
- **evidence běhů** (`RunLedger`) – tabulka `scheduled_task_runs`, která zároveň slouží jako „zábor“ slotu (claim) a jako historie;
- **supervizor** – proces `scheduler:run-task`, který zabere slot, drží zámek a zapisuje výsledek;
- **worker** – podřízený proces `scheduler:execute-job`, ve kterém běží job.

Stručná orientace:

1. **Job** je PHP třída implementující `Emorfiq\Scheduling\Domain\Job` (`run(JobContext)`); závislosti dostává konstruktorem z DI kontejneru ([4.2](#42-plánování--doména-emorfiqschedulingdomain)).
2. **Registrace**: záznam v [config/scheduler-tasks.php](config/scheduler-tasks.php) s id, crontab výrazem a třídou jobu ([2](#2-rychlý-start)).
3. **Spuštění**: `schedule:run` na každém serveru každou minutu spustí pro úlohu, na kterou přišla řada, supervizor; ten zabere slot, vezme zámek a job spustí ve workeru ([3](#průběh-jednoho-běhu)).
4. **Kdy běžela**: každý běh je řádek v tabulce `scheduled_task_runs` (dotaz v [2](#2-rychlý-start)).
5. **Selhání**: zapíše se `failed` s třídou výjimky nebo návratovým kódem, podrobnosti jsou v logu; slot se automaticky neopakuje ([5.8](#58-co-se-ukládá-do-sloupce-error), [5.9](#59-chování-supervizoru-při-chybách-zámku-a-workeru), [10](#10-známá-omezení)).

## 1. O čem to je

Systém má být co nejméně vázaný na knihovny třetích stran, proto potřebuje vlastní rozhraní pro plánovač úloh a pro mutex, za nimiž lze implementaci nad Laravelem kdykoli vyměnit (např. za crunz), aniž by se změnil aplikační kód. Laravelový mutex pro plánovač je postavený na klíči v cache s dlouhým TTL a v provozu na více serverech selhává (kapitola 6), proto je mutex vlastní, se dvěma backendy (MySQL `GET_LOCK` a Redis s obnovovaným pronájmem). Výsledkem je plánovač, který spouští PHP joby podle crontab zápisu tak, že každá úloha běží nejvýše jednou za slot napříč všemi servery, nepřekrývá se sama se sebou (výjimky viz kapitola 10) a každý běh je zaznamenán v databázi.

## 2. Rychlý start

Vše běží v Dockeru; na hostiteli stačí Docker s Compose a `make`, PHP ani Composer nejsou potřeba.

```bash
make setup   # sestaví image, nainstaluje závislosti, nastaví git hooky (core.hooksPath)
make check   # composer validate, ECS, PHPStan, Deptrac, PHPUnit (všechny tři sady testů)
make up      # migrace, MySQL, Redis a dva plánovače scheduler-1 a scheduler-2 (schedule:work)
make down    # SIGTERM plánovačům; běžící supervizory zastaví workery a zapíšou výsledek (5.19)
```

Po dvou až třech minutách ukáže evidence běhů, který server kterou úlohu v kterém slotu spustil:

```bash
docker compose exec -e MYSQL_PWD=scheduler mysql mysql -uscheduler scheduler -e "SELECT task_id, slot, host, outcome FROM scheduled_task_runs WHERE slot >= UTC_TIMESTAMP() - INTERVAL 10 MINUTE ORDER BY slot, task_id"
```

Skutečný výstup z ověřovacího běhu (Redis mutex, výchozí nastavení dema; dotaz položen v 17:23:56 UTC):

```text
task_id           slot                 host         outcome
demo.heartbeat    2026-12-03 17:18:00  scheduler-2  succeeded
demo.slow-report  2026-12-03 17:18:00  scheduler-2  succeeded
demo.heartbeat    2026-12-03 17:19:00  scheduler-2  succeeded
demo.heartbeat    2026-12-03 17:20:00  scheduler-2  succeeded
demo.slow-report  2026-12-03 17:20:00  scheduler-2  skipped_overlap
demo.heartbeat    2026-12-03 17:21:00  scheduler-1  succeeded
demo.heartbeat    2026-12-03 17:22:00  scheduler-1  succeeded
demo.slow-report  2026-12-03 17:22:00  scheduler-1  NULL
demo.heartbeat    2026-12-03 17:23:00  scheduler-1  succeeded
```

- Každá dvojice (úloha, slot) má právě jeden řádek, přestože úlohy plánují oba kontejnery; patří serveru, jehož `INSERT` byl první (je dáno náhodou), proto se servery střídají.
- `demo.slow-report` (každé 2 minuty, job trvá 150 s) v následujícím slotu skončí `skipped_overlap`, protože předchozí běh stále drží zámek. `NULL` znamená, že výsledek ještě není zapsaný: běh probíhá, nebo jeho supervizor skončil dřív, než výsledek zapsal (kapitola 10).
- `demo.heartbeat` zapisuje do `storage/logs/laravel.log` řádek `heartbeat <slot>`.
- Běh přerušený `make down` (stejně jako `docker stop`) skončí jako `failed` s textem `interrupted by shutdown`.

Data MySQL leží v pojmenovaném svazku `mysql-data`, takže historie běhů přežije `make down` i `make up`; ve stejném svazku je i testovací databáze `scheduler_test`. Obojí lze smazat příkazem `docker compose --profile scheduler down -v` (příští start znovu spustí `docker/mysql/init.sql`). Kontejner MySQL je zdravý (a závislé služby startují) až ve chvíli, kdy se aplikační uživatel přihlásí přes TCP a provede dotaz (heslo předává `MYSQL_PWD`, ne příkazová řádka); samotný `mysqladmin ping` by uspěl už u dočasného serveru, který obraz spouští během inicializace. Přihlašovací údaje v `compose.yaml` (`scheduler`/`scheduler`, root `root`, který se smí přihlásit jen zevnitř kontejneru, `MYSQL_ROOT_HOST=localhost`) jsou jen lokální hodnoty pro demo a testy; obrazy jsou zamčené na digest.

```bash
SCHEDULER_MUTEX=mysql make up    # demo s MySQL mutexem místo Redisu
docker compose run --rm -T app php artisan schedule:list
docker compose run --rm -T app php artisan scheduler:run-task demo.heartbeat 2026-12-03T08:00Z
make test ARGS="--testsuite unit"
make shell
```

`schedule:list` ukazuje i slot, který se do příkazu dosadí. Ruční `scheduler:run-task` potřebuje zmigrovanou databázi `scheduler` (běžící `make up`) a pro daný slot proběhne jen jednou; druhé spuštění skončí jako `skipped_already_claimed` (kód 0) a nic nezapíše. Neplatný slot (např. bez `Z`) skončí kódem 2.

Úlohy se definují v [config/scheduler-tasks.php](config/scheduler-tasks.php):

```php
[
    'id' => 'demo.slow-report',        // TaskId: malá písmena, číslice, skupiny spojené . _ -
    'cron' => '*/2 * * * *',           // 5 polí crontabu nebo makro typu @daily (uloží se jako 0 0 * * *)
    'job' => GenerateSlowReport::class, // třída implementující Emorfiq\Scheduling\Domain\Job
    'timezone' => 'UTC',               // nepovinné, výchozí UTC
    'prevent_overlap' => true,         // nepovinné, bool; chybí-li, true (null je chyba)
],
```

Ostatní nastavení je v [config/scheduler.php](config/scheduler.php): `SCHEDULER_MUTEX` (`mysql` | `redis`, výchozí `mysql`; demo používá `redis`), připojení `DB_*` a `REDIS_*` (včetně `REDIS_USERNAME` pro uživatele ACL, `REDIS_PASSWORD` a `REDIS_DB`), TLS k MySQL `MYSQL_ATTR_SSL_CA` (soubor CA; server se ověřuje, dokud `SCHEDULER_MYSQL_SSL_VERIFY` není `false`; prázdná hodnota ověřování nevypne a jiná než logická hodnota je chyba), retence historie `SCHEDULER_RETENTION_DAYS` (výchozí 90 dní, 1–36 500), `SCHEDULER_RETENTION_BATCH_SIZE` (rozsah id na jeden `DELETE`, výchozí 5 000) a `SCHEDULER_RETENTION_PAUSE_MS` (pauza mezi dávkami, výchozí 0; vše kapitola 11), TTL zámku v Redisu (30 000 ms), předpona klíčů v Redisu `SCHEDULER_REDIS_LOCK_PREFIX` (výchozí `scheduler:mutex:`, nesmí být prázdná), `wait_timeout` spojení MySQL zámku `SCHEDULER_MYSQL_LOCK_WAIT_TIMEOUT` (výchozí 60 s, nejméně 10 s), timeout čtení MySQL supervizoru `SCHEDULER_MYSQL_READ_TIMEOUT` (výchozí 15 s, nejméně 5 s), interval dotazování supervizoru (200 ms) a obnovy zámku (10 000 ms; oba nejméně 1 ms a jejich součet musí být menší než polovina TTL v Redisu, resp. `wait_timeout` spojení MySQL zámku, 4.3) a cesta k souboru úloh `SCHEDULER_TASKS_PATH`. V produkci se místo `schedule:work` na každém serveru spouští z crontabu `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`.

## 3. Architektura

### Moduly a vrstvy

Kód je v `src/` pod jmenným prostorem `Emorfiq\`, odděleně od laravelového `app/`. Dva moduly, každý s vrstvami Domain, Application a Infrastructure, a sdílená infrastruktura `Emorfiq\Shared\Infrastructure`. Pravidla závislostí hlídá Deptrac ([deptrac.yaml](deptrac.yaml)).

```text
                       Emorfiq\Mutex                       Emorfiq\Scheduling

Domain          +-----------------------------+     +-----------------------------------------------+
                | LockName, Mutex, Lock,      |     | TaskId, CronExpression, ScheduledSlot,        |
                | MutexException, LockLost,   |     | ScheduledTask, TaskRegistry, Job,             |
                | MutexUnavailable,           |     | JobContext, Scheduler, RunLedger, RunId,      |
                | InvalidLockName             |     | RunFailure, RunOutcome,                       |
                |                             |     | výjimky (SchedulingException...)              |
                +-----------------------------+     +-----------------------------------------------+
                      ^                  ^                                  ^
                      |                  |                                  |
Application           |                  |          +-----------------------------------------------+
                      |                  +----------| TaskSupervisor, JobExecutor, Clock,           |
                      |                             | JobFactory, WorkerLauncher, Worker,           |
                      |                             | ScheduleRun, SupervisorCommand,               |
                      |                             | ShutdownSignal, RunHistoryPruner,             |
                      |                             | RunHistoryRetention                           |
                      |                             +-----------------------------------------------+
                      ^                                                     ^
Infrastructure  +-----------------------------+     +-----------------------------------------------+
                | LazyMutex,                  |     | MySql\MySqlRunLedger, SystemClock,            |
                | MySql\MySqlMutex,           |     | Process\ProcessWorkerLauncher,                |
                | MySql\MySqlLock,            |     | Process\ProcessWorker, Process\WorkerProtocol |
                | Redis\RedisMutex, RedisLock |     | ShutdownFlag, MySql\MySqlRunHistoryPruner     |
                +-----------------------------+     +-----------------------------------------------+
                      ^                                                     ^
Infrastructure  +-----------------------------+     +-----------------------------------------------+
\Laravel        | MutexServiceProvider        |     | LaravelScheduler, RunTaskCommand,             |
                |                             |     | ExecuteJobCommand, ContainerJobFactory,       |
                |                             |     | ConfigTaskLoader, SchedulingServiceProvider,  |
                |                             |     | PruneRunsCommand                              |
                +-----------------------------+     +-----------------------------------------------+

 Šipka = „smí záviset na“. Infrastructure smí záviset i na všech vrstvách nad sebou ve svém
 modulu; Scheduling Infrastructure\Laravel navíc na Mutex Domain (backend zapojuje
 MutexServiceProvider).
 Mimo moduly stojí Emorfiq\Shared\Infrastructure (MySql\MySqlConnectionFactory,
 MySql\ConnectionFailed, MySql\ConnectionLost), na kterém smí záviset Infrastructure
 i Infrastructure\Laravel obou modulů.
```

Pravidla (Deptrac, `composer check` ho spouští s `--fail-on-uncovered`: závislost na třídě mimo všechny vrstvy v [deptrac.yaml](deptrac.yaml) je chyba stejně jako porušení pravidla; třídy PHP a jeho rozšíření, např. PDO a phpredis, se nepočítají):

- **Mutex**: Domain nezávisí na ničem kromě PHP; Infrastructure smí jen na Mutex Domain a Shared Infrastructure; Infrastructure\Laravel navíc na Mutex Infrastructure a `Illuminate\`. Na `Emorfiq\Scheduling` mutex nezávisí, je použitelný samostatně.
- **Shared Infrastructure** (`MySqlConnectionFactory`, její výjimka `ConnectionFailed` a `ConnectionLost`, který rozliší ztracené spojení od jiné chyby dotazu) nezávisí na ničem kromě PHP a PDO; smí ji používat Infrastructure i Infrastructure\Laravel obou modulů.
- **Scheduling**: Domain smí jen na `dragonmantank/cron-expression` (`Cron\`) a o mutexu neví; Application na Scheduling Domain, Mutex Domain (mutex používá výhradně přes jeho doménová rozhraní) a PSR (`Psr\`: PSR-3 logger, PSR-20 hodiny); Infrastructure na Domain, Application, Shared Infrastructure, Symfony (`symfony/process`) a PSR, na modul Mutex ne; Infrastructure\Laravel navíc na Mutex Domain a `Illuminate\`. Na Mutex Infrastructure ani Mutex Infrastructure\Laravel nesmí: výběr backendu, jeho nastavení i kontrolu intervalů supervizoru vůči němu má na starosti `MutexServiceProvider`.
- **`Illuminate\*`** se v `src/` smí objevit jen ve jmenných prostorech `…\Infrastructure\Laravel`; mimo `src/` jen v `app/`, `config/`, `database/`, `bootstrap/` a `tests/` (to už je pravidlo projektu, ne Deptrac).

Laravel tedy rozhoduje, které úlohy jsou v danou minutu na řadě (`LaravelScheduler` je překládá na laravelové události), a poskytuje běhové prostředí: konzolové příkazy, DI kontejner, konfiguraci a proměnné prostředí, logování a handler výjimek pro chyby, které nastanou dřív, než supervizor vznikne (např. nedostupná evidence). Zámky, evidence běhů a spouštění jobů jsou mimo něj. Přechod na crunz (kapitola 7) vymění jen první z těchto rolí, tedy spouštěč: supervizor i worker se dál spouštějí přes `php artisan` s laravelovým DI kontejnerem a konfigurací (`config/scheduler.php`, `config/scheduler-tasks.php`), takže Laravel zůstane běhovým prostředím každé úlohy.

### Průběh jednoho běhu

```text
crontab (každou minutu, na každém serveru)            demo: php artisan schedule:work
  |
  +-- php artisan schedule:run                         Laravel rozhoduje, co je na řadě
        |  ScheduleRun::start(): slot = aktuální UTC minuta, jednou pro celý běh schedule:run
        |  pro každou úlohu na řadě, pokud ScheduleRun::isStillCurrent() (filtr when()):
        +-- odpojeně: (php artisan scheduler:run-task <taskId> <slot> &)          SUPERVIZOR
              |  0. validace argumentů a existence úlohy; chyba -> exit 2, nic se nezapíše
              |     mysqlnd.net_read_timeout procesu = SCHEDULER_MYSQL_READ_TIMEOUT (5.13)
              |     sestavení supervizoru: chybná konfigurace mutexu -> výjimka, nic se nezapíše
              |     přišel-li už signál (5.19) -> SkippedShutdown: slot nezabírat, nic nezapsat, exit 1
              |  1. RunLedger::claim(task, slot, host, now)
              |       INSERT do scheduled_task_runs, UNIQUE(task_id, slot)
              |       duplicita -> SkippedAlreadyClaimed (žádný zápis), exit 0
              |       chyba -> zalogovat (Task run claim failed), na stderr "<FQCN>", exit 1
              |         (prošel-li INSERT a ztratila se jen odpověď, zůstane otevřený řádek)
              |  2. pokud preventOverlap: Mutex::tryAcquire("task.<taskId>")
              |       obsazeno -> finish(SkippedOverlap), exit 0
              |  3. přišel-li už signál -> finish(Failed, "interrupted by shutdown"), exit 1
              |     jinak WorkerLauncher::start(task, slot)
              |       |
              |       +-- php artisan scheduler:execute-job <taskId> <slot>       WORKER
              |             JobExecutor: TaskRegistry::get -> JobFactory::create -> Job::run(JobContext)
              |             výjimka -> PSR-3 log (error, s výpisem zásobníku), na stderr "Třída: zpráva"
              |                        a poslední řádek "scheduler:failed-job-exception=<FQCN>", exit 1
              |     smyčka, dokud worker běží: každých 200 ms Worker::isRunning(), každých 10 s Lock::refresh()
              |       LockLost         -> zalogovat, přestat obnovovat, worker běží dál
              |       MutexUnavailable -> zalogovat (jednou za sérii chyb), zkusit příště znovu
              |     SIGTERM/SIGINT/SIGQUIT/SIGHUP (ShutdownSignal) -> zastavit worker,
              |       finish(Failed, "interrupted by shutdown"), exit 1 (5.19)
              |  4. exit 0 -> finish(Succeeded); jinak finish(Failed, "<FQCN> (exit code N)" | "exit code N")
              |     neočekávaná výjimka v krocích 2-4 ještě před zápisem výsledku
              |       -> zastavit worker (pokud běží), finish(Failed, "<FQCN>")
              |          (selže-li i tento zápis, jen se zaloguje), na stderr "<FQCN>", exit 1
              |     selže-li samotný zápis výsledku (finish), Failed se už nezapisuje a řádek zůstane otevřený
              |  5. finally: Lock::release(); chyba uvolnění se jen zaloguje
              |
              exit 0 (Succeeded, SkippedAlreadyClaimed, SkippedOverlap) | 1 (Failed, SkippedShutdown)
```

Klíčové vlastnosti tohoto toku:

- **Nejvýše jeden běh na slot** zajišťuje unikátní klíč v evidenci, ne zámek. Server, jehož hodiny jdou o pár sekund pozadu, nespustí krátký job znovu, i když ho první server mezitím dokončil a zámek uvolnil.
- **Žádný překryv, dokud se zámek drží**: zajišťuje ho zámek `task.<id>`, který supervizor drží po celou dobu běhu workeru. Když o něj přijde (pronájem v Redisu vyprší, spojení MySQL zanikne), worker záměrně běží dál a překryv s dalším během je možný ([10](#10-známá-omezení), fencing token).
- **Izolace**: každá úloha běží ve vlastních procesech; pomalý nebo padající job neovlivní ostatní.
- **Zámek drží proces, který na práci dohlíží** (supervizor), a tentýž proces ho také uvolňuje. Obnova pronájmu běží v jiném procesu než job, takže ji job nemůže zablokovat.

### Mapa souborů

- `src/Mutex/{Domain,Infrastructure/{MySql,Redis,Laravel}}` – mutex; `src/Scheduling/{Domain,Application,Infrastructure/{MySql,Process,Laravel}}` – plánovač; `src/Shared/Infrastructure/MySql` – `MySqlConnectionFactory` a `ConnectionLost`, sdílené mutexem i evidencí běhů.
- `app/Jobs/Scheduled` – ukázkové joby `WriteHeartbeat` a `GenerateSlowReport` a job `PruneRunHistory`, který maže starou historii běhů (`RunHistoryRetention`, `MySqlRunHistoryPruner`, příkaz `scheduler:prune-runs`, kapitola 11); `config/scheduler.php`, `config/scheduler-tasks.php` – konfigurace a seznam úloh; `database/migrations` – tabulka `scheduled_task_runs`.
- `tests/{Unit,Integration,EndToEnd}`, `tests/Contract` (sdílená sada testů mutexu), `tests/Support` (testovací náhražky, tzv. fakes).

## 4. Rozhraní

Signatury jsou převzaté z kódu; u každého parametru je uveden jeho význam a u metod výjimky, které patří ke kontraktu. Proč mají rozhraní právě tento tvar a jaké byly alternativy, shrnuje [5.17](#517-tvar-rozhraní).

### 4.1 Mutex (`Emorfiq\Mutex\Domain`)

```php
final readonly class LockName
{
    public static function fromString(string $name): self;
    public function toString(): string;
    public function equals(self $other): bool;
}

interface Mutex
{
    public function tryAcquire(LockName $name): ?Lock;
    public function acquire(LockName $name, int $timeoutMs): ?Lock;
}

interface Lock
{
    public function name(): LockName;
    public function isHeld(): bool;
    public function refresh(): void;
    public function release(): void;
}
```

- `LockName::fromString`: `$name` – 1–200 znaků z `[A-Za-z0-9._:-]`, rozlišuje velikost písmen; jinak `InvalidLockName`. Omezení konkrétního backendu (MySQL má limit 64 znaků) řeší adaptér, ne volající.
- `tryAcquire`: `$name` – jméno zámku; nikdy neblokuje; vrací `null`, když zámek drží jiný vlastník (nebo už tento vlastník).
- `acquire`: `$name` – jméno zámku; `$timeoutMs` – jak dlouho nejvýše čekat v milisekundách, `0` se chová jako `tryAcquire`, záporná hodnota vyhodí `\InvalidArgumentException`; `null` po vypršení. Backend smí čekání zaokrouhlit nahoru na svou granularitu: MySQL čeká celé sekundy (5.11), takže `acquire($name, 1)` může čekat až 1 s. Plánovač používá jen `tryAcquire`; v procesu supervizoru platí timeout čtení MySQL (5.13), takže tam musí být čekání MySQL `acquire()` kratší než timeout čtení.
- Obě metody vyhazují `MutexUnavailable`, když backend není dostupný nebo nedokáže odpovědět; MySQL i tehdy, když selže kontrola vlastnictví téhož jména drženého na stejném spojení (5.11).
- `name()` – jméno, pod kterým byl zámek získán.
- `isHeld()` – zeptá se backendu, zda zámek stále drží tento vlastník. Když je backend nedostupný nebo neodpoví, vyhazuje `MutexUnavailable`. MySQL vrací `false` jen při ztraceném spojení (chyby 2006, 2013, 4031), protože se spojením zaniká i zámek; jiná chyba dotazu na vlastnictví (např. přerušený dotaz) je `MutexUnavailable` a objekt zámku zůstane použitelný, takže pozdější `isHeld()`, `refresh()` i `release()` mohou uspět. Totéž se pak projeví v `refresh()` a `release()` a u MySQL i v `tryAcquire()`/`acquire()`, které kontrolují jen zámek téhož jména držený na stejném spojení (5.11).
- `refresh()` – prodlouží pronájem (Redis), resp. ověří spojení a vlastnictví (MySQL). `LockLost`, když zámek tento vlastník už nedrží (i po `release()`); `MutexUnavailable` při výpadku backendu, kdy zámek může dál platit a volající smí obnovu zopakovat.
- `release()` – uvolní zámek jen tehdy, drží-li ho tento vlastník; opakované volání nic nedělá. Při nedostupném backendu vyhazuje `MutexUnavailable` a zámek může dál existovat, dokud nevyprší (Redis) nebo dokud se nezavře jeho spojení (MySQL).
- Objekt `Lock` představuje právě jedno získání. Po uvolnění nebo ztrátě už nikdy neovlivní pozdějšího držitele téhož jména, ani když ho získal stejný `Mutex`: `isHeld()` vrací `false`, `refresh()` vyhazuje `LockLost`, `release()` nic nedělá.

Výjimky: `abstract class MutexException extends \RuntimeException`, potomci `LockLost`, `MutexUnavailable`, `InvalidLockName`.

Implementace (Infrastructure bez Laravelu; továrna spojení a `ConnectionLost` jsou v `Emorfiq\Shared\Infrastructure\MySql`, protože je používá mutex i evidence běhů):

```php
final class MySqlMutex implements Mutex { public function __construct(private readonly \PDO $connection); }

final readonly class RedisMutex implements Mutex
{
    public const int MAX_TTL_MS = 86_400_000;

    public function __construct(private \Redis $redis, private int $ttlMs = 30_000, private string $keyPrefix = 'mutex:');
}

final class LazyMutex implements Mutex
{
    /** @param \Closure(): Mutex $connect */
    public function __construct(private readonly \Closure $connect);
}

final class MySqlConnectionFactory
{
    public static function create(string $host, int $port, string $database, string $username, #[\SensitiveParameter] string $password, ?string $sslCa = null, bool $verifyServerCert = true): \PDO;

    /** @return array<int, mixed> */
    public static function options(?string $sslCa = null, bool $verifyServerCert = true): array;
}

final readonly class ConnectionLost { public static function is(\PDOException $exception): bool; }
```

- `MySqlMutex`: `$connection` – vyhrazené PDO spojení, které nesdílí nikdo jiný; zámek žije a zaniká s ním. Server ho uvolní hned, když se spojení zavře; když držitel zmizí bez zavření spojení (výpadek napájení, přerušení sítě), až po `wait_timeout` spojení. Držitel proto musí na spojení posílat dotaz (`refresh()`) častěji; `MutexServiceProvider` nastavuje `wait_timeout` na `SCHEDULER_MYSQL_LOCK_WAIT_TIMEOUT` (5.13). Proto je `Mutex` z kontejneru určený pro krátce žijící procesy, jako je jeden supervizor (kapitola 10).
- `RedisMutex`: `$redis` – vyhrazený klient phpredis bez serializeru (jinak by Lua skripty nenašly shodu tokenu; konstruktor ho odmítne); `$ttlMs` – délka pronájmu, 1 ms až `MAX_TTL_MS` (1 den); `$keyPrefix` – předpona klíče, klíč je `<prefix><jméno zámku>`. `MutexServiceProvider` předává `SCHEDULER_REDIS_LOCK_PREFIX` (výchozí `scheduler:mutex:`); prázdnou předponu i TTL mimo rozsah odmítne výjimkou `\InvalidArgumentException` hned při sestavení mutexu. Předpona má končit oddělovačem (např. `:`), aby předpona jedné aplikace spolu se jménem zámku nikdy nedala klíč jiné aplikace.
- `LazyMutex`: `$connect` – sestaví skutečný backend; volá se až při prvním `tryAcquire()` nebo `acquire()`, po neúspěchu znovu při dalším volání, po úspěchu se backend použije pro všechna další volání. `RedisException` (i odmítnuté `AUTH` nebo `SELECT`) a `ConnectionFailed` převede na `MutexUnavailable` bez řetězení původní výjimky, jejíž výpis zásobníku (stack trace) může obsahovat heslo; ostatní výjimky propustí beze změny, aby se chyba konfigurace nebo programu neschovala za nedostupný backend. `MutexServiceProvider` jím obaluje oba backendy, takže vytvoření supervizoru nepotřebuje spojení k mutexu. Konfiguraci (backend, předponu, TTL, `wait_timeout`, intervaly supervizoru, 4.3) ale ověří hned při sestavení, takže chybné nastavení selže dřív, než supervizor zabere slot.
- `MySqlConnectionFactory::create`: `$host`, `$port` – server MySQL; `$database` – schéma, u mutexu i součást jména zámku (5.11); `$username` – uživatel; `$password` – heslo, díky `#[\SensitiveParameter]` se neobjeví ve výpisu zásobníku; `$sslCa` – soubor CA, který zapne TLS (`null` nebo prázdný = bez šifrování); `$verifyServerCert` – ověřit certifikát serveru. `options()` vrací volby PDO (režim výjimek, skutečné prepared statements, timeout, TLS). Chyba připojení je `final class ConnectionFailed extends \RuntimeException` bez řetězené původní výjimky (5.13).
- `ConnectionLost::is`: `$exception` – chyba PDO; `true` jen pro ztracené spojení (2006 server gone away, 2013 lost connection, 4031 odpojení pro nečinnost). Používá ji `MySqlLock` (ztráta zámku) i `MySqlRunLedger` (opakovaný zápis výsledku).

### 4.2 Plánování – doména (`Emorfiq\Scheduling\Domain`)

```php
interface Scheduler
{
    public function schedule(ScheduledTask $task): void;
    /** @return list<ScheduledTask> */
    public function tasks(): array;
}

final readonly class ScheduledTask
{
    /** @var class-string<Job> */
    public string $job;

    public function __construct(
        public TaskId $id,
        public CronExpression $cron,
        string $job,
        public \DateTimeZone $timezone = new \DateTimeZone('UTC'),
        public bool $preventOverlap = true,
    );
}

final readonly class TaskId
{
    public static function fromString(string $id): self;
    public function toString(): string;
    public function equals(self $other): bool;
}

final readonly class CronExpression
{
    public static function fromString(string $expression): self;
    public function toString(): string;
}

final readonly class ScheduledSlot
{
    public static function fromDateTime(\DateTimeImmutable $dateTime): self;
    public static function fromString(string $value): self;
    public function toString(): string;
    public function toDateTime(): \DateTimeImmutable;
    public function equals(self $other): bool;
}

interface Job { public function run(JobContext $context): void; }

final readonly class JobContext
{
    public function __construct(public TaskId $taskId, public ScheduledSlot $slot);
}

final class TaskRegistry
{
    public function add(ScheduledTask $task): void;
    /** @param \Closure(): ScheduledTask $definition */
    public function defer(TaskId $id, \Closure $definition): void;
    public function get(TaskId $id): ScheduledTask;
    /** @return list<ScheduledTask> */
    public function all(): array;
}
```

- `schedule`: `$task` – úloha k zaplánování; duplicitní id vyhodí `DuplicateTask`. `tasks()` – všechny zaplánované úlohy; čte je backend (Laravel, případně crunz) a překládá na své události (kontrakt backendu shrnuje 5.17).
- `ScheduledTask`: `$id` – stabilní identifikátor, součást klíče v evidenci i jména zámku; `$cron` – kdy úloha běží; `$job` – třída jobu, musí existovat, implementovat `Job` a být instancovatelná, jinak `InvalidScheduledTask`; `$timezone` – pásmo, ve kterém se vyhodnocuje crontab výraz (slot je vždy v UTC); `$preventOverlap` – zda se má další běh přeskočit, dokud předchozí drží zámek.
- `TaskId::fromString`: `$id` – 1–100 znaků, skupiny `[a-z0-9]` spojené jedním `.`, `_` nebo `-` (např. `billing.send-invoices`); jinak `InvalidTaskId`.
- `CronExpression::fromString`: `$expression` – pět polí crontabu nebo makro (`@daily`, …); uloží se v kanonickém tvaru s makrem rozepsaným na pět polí (`@daily` → `0 0 * * *`), protože backendy s pěti poli počítají (laravelový `schedule:list` s makrem padá). Odmítne se i výraz, který nikdy nenastane (např. `0 0 31 2 *`); chyba je `InvalidCronExpression`.
- `ScheduledSlot::fromDateTime`: `$dateTime` – libovolný okamžik v libovolném pásmu; převede se do UTC a ořízne na minutu. `fromString`: `$value` – přesně `Y-m-d\TH:i\Z` (např. `2026-12-03T08:00Z`) a skutečné datum; jinak `InvalidScheduledSlot`.
- `run`: `$context` – kontext běhu (`$taskId` – úloha, `$slot` – plánovaná minuta); job se z něj dozví, který slot obsluhuje (např. „report za 08:00“), a může tak být idempotentní. Neúspěch signalizuje výjimkou.
- `TaskRegistry::add`: `$task` – nová úloha; duplicitní id → `DuplicateTask`. `defer`: `$id` – id úlohy (duplicita se kontroluje hned), `$definition` – sestaví úlohu s tímto id až při prvním použití: `get` sestaví jen hledanou úlohu, `all` všechny (5.15). `get`: `$id` – hledaná úloha; neznámá → `UnknownTask`.

Úlohy se registrují při startu aplikace, kdykoli během bootu (i poté, co si Laravel sestavil `Schedule`). Každý proces (`schedule:run`, supervizor, worker) ale musí zaregistrovat stejné definice, protože supervizor a worker úlohu dohledávají podle id ve vlastním registru; proto patří do konfigurace nebo service provideru, ne do jednorázového kódu. Úlohy z `config/scheduler-tasks.php` vkládá `SchedulingServiceProvider` při prvním použití registru přímo do něj jako odložené definice (`TaskRegistry::defer()`, 5.15); `LaravelScheduler` je zaregistruje stejně jako úlohy z `schedule()`.

```php
interface RunLedger
{
    public function claim(TaskId $id, ScheduledSlot $slot, string $host, \DateTimeImmutable $startedAt): ?RunId;
    public function finish(RunId $run, RunOutcome $outcome, \DateTimeImmutable $finishedAt, ?RunFailure $failure): void;
}

final readonly class RunFailure
{
    public ?string $exceptionClass;
    public ?int $exitCode;

    public static function fromException(\Throwable $exception, ?int $exitCode = null): self;
    public static function fromExitCode(int $exitCode, ?string $exceptionClass = null): self;
    public static function interrupted(): self;
    public static function isWellFormedClassName(string $class): bool;
    public function toString(): string;
}

final readonly class RunId { public function __construct(public int $value); }

enum RunOutcome: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case SkippedAlreadyClaimed = 'skipped_already_claimed';
    case SkippedOverlap = 'skipped_overlap';
    case SkippedShutdown = 'skipped_shutdown';

    public function isPersisted(): bool;
    public function assertRecordable(?RunFailure $failure): void;
}
```

- `claim`: `$id` a `$slot` – dvojice, která smí být zabrána jen jednou; `$host` – jméno serveru pro historii (zkrátí se na 255 znaků); `$startedAt` – čas zabrání (uloží se v UTC s mikrosekundami). Vrací `null`, pokud slot už zabral jiný proces.
- `finish`: `$run` – běh vrácený z `claim`; `$outcome` – výsledek; `$finishedAt` – čas dokončení; `$failure` – popis selhání nebo `null`. Uzavře jen otevřený běh, jinak `RunNotOpen`. `finish()` odmítne výjimkou `\InvalidArgumentException` dřív, než se dotkne databáze, výsledek, který se do evidence nezapisuje (`SkippedAlreadyClaimed`, `SkippedShutdown`), `Failed` bez `RunFailure` i `Succeeded`/`SkippedOverlap` s ním; pravidlo je na jediném místě, v `RunOutcome::assertRecordable()`. Selhání uloží jako `RunFailure::toString()`, takže do evidence se dostane jen třída výjimky, návratový kód nebo pevný text (5.8).
- `RunFailure::fromException`: `$exception` – výjimka, ze které se vezme jen třída (u anonymní třídy nejbližší pojmenovaný předek); `$exitCode` – volitelný návratový kód. `fromExitCode`: `$exitCode` – návratový kód workeru; `$exceptionClass` – třída ohlášená jiným procesem, ponechá se, jen když ji přijme `isWellFormedClassName()` (`$class` – nejvýše 200 znaků a syntakticky jméno třídy; třídu nenačítá). Existenci třídy ověřuje ten, kdo jméno čte z jiného procesu (`ProcessWorker::failureClass()`, 5.8). `interrupted()` – běh ukončený signálem (5.19), jen pevný text. `toString()` – `"<FQCN> (exit code N)"`, `"exit code N"`, holý `"<FQCN>"` nebo `"interrupted by shutdown"`.
- `RunId`: `$value` – kladné id řádku v evidenci; jinak `InvalidRunId`.
- `RunOutcome`: do evidence se zapisují jen `Succeeded`, `Failed` a `SkippedOverlap` (`isPersisted()`). `SkippedAlreadyClaimed` (řádek patří vítězi) a `SkippedShutdown` (signál k ukončení ještě před záborem, slot zůstal volný) vrací jen supervizor. `assertRecordable()`: `$failure` – selhání předávané do `finish()`; pravidla výše vynucuje výjimkou `\InvalidArgumentException`.

Výjimky: `abstract class SchedulingException extends \RuntimeException`, potomci `InvalidTaskId`, `InvalidCronExpression`, `InvalidScheduledSlot`, `InvalidScheduledTask`, `InvalidRunId`, `DuplicateTask`, `UnknownTask`, `RunNotOpen`. Zprávy zkracují vstup na 50 znaků a escapují ho.

### 4.3 Plánování – aplikační vrstva (`Emorfiq\Scheduling\Application`)

```php
interface Clock extends \Psr\Clock\ClockInterface
{
    public function sleep(int $milliseconds): void;
    public function monotonicMs(): int;
}

final readonly class ScheduleRun
{
    public static function start(Clock $clock): self;
    public function slot(): ScheduledSlot;
    public function isStillCurrent(): bool;
}

final class SupervisorCommand
{
    public const string NAME = 'scheduler:run-task';

    /** @return list<string> */
    public static function arguments(TaskId $id, ScheduledSlot $slot): array;
}

interface ShutdownSignal { public function requested(): bool; }

interface JobFactory
{
    /** @param class-string<Job> $class */
    public function create(string $class): Job;
}

interface WorkerLauncher { public function start(TaskId $id, ScheduledSlot $slot): Worker; }

interface Worker
{
    public function isRunning(): bool;
    public function exitCode(): ?int;
    public function stop(): void;
    public function errorOutput(): string;
    public function failureClass(): ?string;
}

interface RunHistoryPruner { public function prune(\DateTimeImmutable $before, int $batchSize): int; }
```

- `Clock`: `sleep`: `$milliseconds` – jak dlouho čekat; PSR-20 je rozšířeno, aby smyčka supervizoru a joby běžely v testech ve falešném čase. `monotonicMs()` – milisekundy od libovolného počátku, které se se změnou systémového času neposunou (`hrtime()`); supervizor z nich počítá interval obnovy, takže ani krok hodin zpět (NTP) obnovu nezastaví.
- `ScheduleRun` – jeden průchod backendu (`schedule:run`, crunz). `start`: `$clock` – hodiny, ze kterých se slot spočte jednou (aktuální UTC minuta); `slot()` – slot společný pro všechny úlohy průchodu; `isStillCurrent()` – zda je UTC minuta stále rovna slotu; backend musí úlohu přeskočit, když už není (5.10).
- `SupervisorCommand` – příkazová řádka, kterou backend spouští: `NAME` je jméno příkazu, `arguments`: `$id` – úloha, `$slot` – slot průchodu; vrací `[id, slot]`. Že pořadí odpovídá signatuře `{taskId} {slot}` v `RunTaskCommand`, hlídají `SupervisorCommandTest`, `LaravelSchedulerTest` a end-to-end `ScheduleRunTest`.
- `ShutdownSignal::requested()` – zda proces supervizoru dostal `SIGTERM`, `SIGINT`, `SIGQUIT` nebo `SIGHUP`. Implementace `ShutdownFlag` (singleton v kontejneru) má navíc `request()`, které volá obsluha signálu v `RunTaskCommand` (5.19).
- `JobFactory::create`: `$class` – třída jobu z `ScheduledTask::$job`; implementace nad Laravelem ji sestaví DI kontejnerem (joby tak mohou mít závislosti v konstruktoru).
- `WorkerLauncher::start`: `$id` – úloha, jejíž job má worker spustit; `$slot` – slot, který worker předá jobu.
- `Worker::exitCode()` – návratový kód, `null` dokud worker běží. `stop()` – ukončí proces workeru (nic nedělá, když už skončil); jen při neočekávané chybě supervizoru a při signálu (5.19). `errorOutput()` – konec stderr, nedůvěryhodný, jen pro log.
- `failureClass()` – třída výjimky ohlášená značkou na posledním řádku stderr (5.8), nebo `null`. Implementace smí vrátit jen jméno, které ověřila jako existující třídu implementující `Throwable` (`RunFailure` kontroluje jen formát); supervizor stderr nikdy neparsuje.

```php
final readonly class TaskSupervisor
{
    public function __construct(
        private TaskRegistry $tasks,
        private RunLedger $ledger,
        private Mutex $mutex,
        private WorkerLauncher $launcher,
        private Clock $clock,
        private ShutdownSignal $shutdown,
        private LoggerInterface $logger,
        private string $host,
        private int $pollIntervalMs = 200,
        private int $refreshIntervalMs = 10_000,
    );

    public function run(TaskId $id, ScheduledSlot $slot): RunOutcome;
}

final readonly class JobExecutor
{
    public function __construct(private TaskRegistry $tasks, private JobFactory $factory);
    public function execute(TaskId $id, ScheduledSlot $slot): void;
}

final readonly class RunHistoryRetention
{
    public function __construct(private RunHistoryPruner $pruner, private Clock $clock, private LoggerInterface $logger, private int $days, private int $batchSize);
    public function prune(?int $days = null, ?int $batchSize = null): int;
}
```

- `TaskSupervisor`: `$tasks` – registr úloh; `$ledger` – evidence běhů; `$mutex` – mutex pro zákaz překryvu; `$launcher` – spouštěč workeru; `$clock` – hodiny a čekání; `$shutdown` – zda má supervizor skončit, čte se před záborem, těsně před spuštěním workeru a v každém kroku smyčky (5.19); `$logger` – PSR-3 logger; `$host` – jméno serveru do evidence (`gethostname()`).
- `$pollIntervalMs` – jak často se ptát, zda worker ještě běží; `$refreshIntervalMs` – jak často obnovovat zámek. Oba musí být nejméně 1 ms (0 by smyčku roztočilo naprázdno, záporná hodnota by selhala v `usleep()` až za běhu workeru); menší hodnotu konstruktor odmítne výjimkou `\InvalidArgumentException`, a protože supervizor vzniká dřív, než zabere slot, chybná hodnota slot nespotřebuje.
- 10 s je třetina výchozího TTL v Redisu, takže pronájem spolehlivě přežije jednu nepovedenou obnovu; po dvou nepovedených (T+10 s, T+20 s) připadne třetí pokus přesně na hranu TTL. Výpadek Redisu kratší než 10 s se přežije vždy, pokud Redis klíč zachová, delší než 20 s nikdy; mezi 10 a 20 s záleží na tom, kolik pokusů o obnovu do výpadku padne. Obnova se provádí jen mezi dvěma dotazy na worker, takže může přijít až o jeden interval dotazování později. `MutexServiceProvider` proto při sestavení mutexu výjimkou `\InvalidArgumentException` odmítne, když součet `scheduler.supervisor.refresh_interval_ms` + `scheduler.supervisor.poll_interval_ms` není ostře menší než polovina `scheduler.redis.ttl_ms` (pronájem by vypršel po jediné nepovedené obnově), resp. polovina `scheduler.mysql.lock_wait_timeout_s` (server by nečinné spojení zavřel i se zámkem). Výchozí 200 + 10 000 ms podmínku splňují s rezervou.
- `run`: `$id` – úloha; `$slot` – slot běhu. Vrací výsledek běhu (algoritmus v kapitole 3); `SkippedShutdown` bez řádku v evidenci, když o ukončení požádal signál ještě před záborem.
- `JobExecutor` (používá ho worker; o zámcích ani evidenci neví): `$tasks` – registr, `$factory` – továrna jobů; `execute`: `$id` – úloha, `$slot` – slot předaný jobu v `JobContext`.
- `RunHistoryPruner::prune`: `$before` – smaže všechny běhy se slotem dřívějším než tento okamžik bez ohledu na výsledek; `$batchSize` – nejvýše tolik řádků na příkaz (pod 1 → `\InvalidArgumentException`); vrací počet smazaných běhů. Implementace smí ponechat nedávné běhy, které by hodiny serveru jdoucí napřed zařadily před `$before`. `RunHistoryRetention` (příkaz `scheduler:prune-runs` i job `PruneRunHistory`): `$days`, `$batchSize` – výchozí retence a dávka z konfigurace; `prune`: `$days` – kolik dní historie ponechat (1 až 36 500), `$batchSize` – 100 až 50 000; jinak `\InvalidArgumentException` ještě před mazáním. Hranici spočte z `Clock` v UTC a počet smazaných zaloguje (`info`, `Run history pruned`).

### 4.4 Zapojení do Laravelu (`Emorfiq\Scheduling\Infrastructure\Laravel`)

```php
final class LaravelScheduler implements Scheduler
{
    public function __construct(private readonly TaskRegistry $tasks);
    public function schedule(ScheduledTask $task): void;
    public function tasks(): array;
    public function registerWith(Schedule $schedule, ScheduleRun $run): void;
}
```

- `$tasks` – registr úloh (singleton v kontejneru); `schedule()` do něj přidává, `tasks()` z něj čte.
- `registerWith`: `$schedule` – laravelový `Illuminate\Console\Scheduling\Schedule`; `$run` – průchod `schedule:run`, který `SchedulingServiceProvider` vytvoří jednou za proces, když se poprvé sestavuje `Schedule`. Každou úlohu zaregistruje jako `exec('(php artisan scheduler:run-task <id> <slot> &)')->cron(...)->timezone(...)->when($run->isStillCurrent(...))->name(id)->appendOutputTo(storage/logs/scheduler.log)`, tedy událost na popředí, jejíž shell supervizor odpojí a hned skončí (5.5); argumenty escapuje `ProcessUtils::escapeArgument()`. Je to jediné místo, které se dotýká laravelového plánovače.
- `Schedule` a `ScheduleRun` si zapamatuje; úloha přidaná přes `schedule()` až potom se na tentýž `Schedule` zaregistruje hned (stejnou metodou). Žádná úloha se na jeden `Schedule` nezaregistruje dvakrát a jiný `ScheduleRun` pro už připojený `Schedule` odmítne `\LogicException` (události nesou slot prvního průchodu).

Konzolové příkazy:

```text
scheduler:run-task {taskId : Task id} {slot : Scheduled minute, e.g. 2026-12-03T08:00Z}
scheduler:execute-job {taskId} {slot}        (skrytý, spouští ho jen supervizor)
scheduler:prune-runs {--days=} {--batch=}    (retence historie, kapitola 11)
```

- `scheduler:run-task` vrací `0` pro `Succeeded`, `SkippedAlreadyClaimed` a `SkippedOverlap`, `1` pro `Failed` (i přerušený signálem), `SkippedShutdown` a neočekávanou výjimku supervizoru, `2` pro neplatný vstup (5.14). Vstup (formát id a slotu, existence úlohy) ověří dřív, než otevře jakékoli spojení, pak nastaví svému procesu `mysqlnd.net_read_timeout` (5.13) a teprve potom sestaví supervizor; chybná konfigurace mutexu, intervalů nebo timeoutu čtení tak skončí výjimkou dřív, než se zabere slot.
- `scheduler:execute-job` vrací `0` při úspěchu, `1` při výjimce (i chybě konfigurace nebo kontejneru). Výjimku nejdřív zapíše do PSR-3 logu (`error`, kontext `task`, `slot`, `exception` s výpisem zásobníku), pak na stderr „Třída: zpráva“ a nakonec značku s třídou výjimky; selhání logování značku nezablokuje.
- `scheduler:prune-runs` vrací `0` a vypíše počet smazaných běhů, `2` s jednořádkovou chybou pro neplatné `--days`, `--batch` nebo nastavení `scheduler.retention.*` (nic nesmaže).

Další třídy: `PruneRunsCommand` (`scheduler:prune-runs`), `ContainerJobFactory` (`JobFactory` přes kontejner), `ConfigTaskLoader` (načítá `config/scheduler-tasks.php`, 5.15), `SchedulingServiceProvider` (zapojení) a `MutexServiceProvider` v `Emorfiq\Mutex\Infrastructure\Laravel`.

### 4.5 Implementace bez Laravelu (`Emorfiq\Scheduling\Infrastructure`)

`MySql\MySqlRunLedger`, `MySql\MySqlRunHistoryPruner` (maže po rozsazích primárního klíče v dávkách s autocommitem, volitelná pauza `scheduler.retention.pause_ms`, běhy posledního dne podle hodin databáze nikdy nesmaže), `SystemClock`, `ShutdownFlag` a `Process\ProcessWorkerLauncher`, `Process\ProcessWorker` a `Process\WorkerProtocol` (`symfony/process`). `ProcessWorkerLauncher` dostane obecný příkaz `list<string> $commandPrefix` a připojí k němu id úlohy a slot; `SchedulingServiceProvider` mu předá `[PHP_BINARY, '-d', 'zend.exception_ignore_args=1', <base>/artisan, 'scheduler:execute-job']`, protože worker loguje výjimky s výpisem zásobníku a nesmí spoléhat na `php.ini` image. Proces se spouští polem argumentů bez shellu a bez časového limitu. `WorkerProtocol::FAILURE_MARKER` je jediné místo se značkou, kterou worker vypisuje a `ProcessWorker` čte.

Tabulka `scheduled_task_runs`: `id` BIGINT PK, `task_id` VARCHAR(100) `ascii_bin` (rozlišuje velikost písmen jako `TaskId`), `slot` DATETIME, `host` VARCHAR(255), `outcome` VARCHAR(32) `ascii_bin` NULL (`NULL` = výsledek ještě nezapsán; ne ENUM, nový výsledek nesmí vyžadovat změnu schématu), `error` TEXT NULL, `started_at` DATETIME(6), `finished_at` DATETIME(6) NULL, UNIQUE(`task_id`, `slot`), INDEX(`slot`), INDEX(`outcome`, `slot`) pro dotazy podle času (kapitola 11). Časy jsou v UTC.

## 5. Rozhodnutí a alternativy

Kapitoly 5.1–5.7 jsou rozhodnutí z návrhu, 5.8–5.19 rozhodnutí, která vyplynula až při implementaci a revizích.

### 5.1 Kde se mutex zapojuje

**Zvoleno: supervizor obaluje každou úlohu vlastním mutexem sám; Laravel jen rozhoduje, co je na řadě.** Laravelové `withoutOverlapping()` ani `onOneServer()` se nepoužívají. Plánovač je tak jen „spouštěč“ příkazu `scheduler:run-task` a chování zámků je plně pod kontrolou aplikace.

Zamítnuto: implementovat laravelová rozhraní `EventMutex` / `SchedulingMutex` vlastním mutexem a ponechat `withoutOverlapping()`. Laravelový kontrakt je postavený na TTL (`expiresAt` v minutách), zámek u úloh na pozadí uvolňuje jiný proces (`schedule:finish`) a crunz místo toho používá `symfony/lock`; po přepnutí na crunz by se chování zamykání změnilo. Takto poslouží stejný zamykací kód beze změny i crunzu.

### 5.2 Backend mutexu

**Zvoleno: MySQL i Redis za jedním rozhraním, výběr konfigurací `SCHEDULER_MUTEX`.**

- **MySQL `GET_LOCK()`**: zámek je vázaný na spojení a nemá TTL, takže dlouhý job o něj vypršením nepřijde, dokud ho supervizor obnovuje. Okamžitě se uvolní, když proces zanikne a spojení se zavře (pád, SIGKILL, OOM); po výpadku napájení nebo přerušení sítě až po `wait_timeout` spojení (`SCHEDULER_MYSQL_LOCK_WAIT_TIMEOUT`, výchozí 60 s místo 8 hodin MySQL). Riziko: s přerušeným spojením zámek tiše zmizí a nefunguje za poolery spojení (ProxySQL) ani na Galera multi-master.
- **Redis `SET NX PX` s tokenem vlastníka**: krátké TTL (30 s) obnovované během běhu; po pádu procesu se zámek uvolní nejpozději do jednoho TTL. Riziko: restart Redisu bez persistence nebo failover zámek ztratí.
- Obě implementace i `InMemoryMutex` pro unit testy procházejí stejnou sadou testů kontraktu (`tests/Contract/Mutex/MutexContractTestCase`, 15 testů), což dokládá, že jsou zaměnitelné. Mutex a evidence jsou nezávislé, takže „Redis mutex + MySQL evidence“ (výchozí v demu) je plnohodnotná kombinace.

Zamítnuto: `flock()` (funguje jen na jednom serveru); jediný backend (předjímal by infrastrukturu, o které zadání nic neříká, otázky 2 a 3).

### 5.3 Co je úloha

**Zvoleno: pouze PHP třídy implementující `Job`.** Zamítnuto: **closures** (nemají stabilní identitu pro klíč zámku a evidence, nepřenesou se do crunzu a nedají se samostatně otestovat); **shell příkazy** (zatím ne, v produkci by se hodily, kapitola 8); **laravelové joby (`ShouldQueue`) nebo příkazy (`Command`)** (svázaly by aplikační kód s Laravelem).

### 5.4 Duplicitní běhy napříč servery

**Zvoleno: zábor slotu (claim) v MySQL tabulce s unikátním klíčem (`task_id`, `slot`); tatáž tabulka je historie běhů.** Zámek držený jen po dobu běhu nestačí: server B, jehož hodiny jdou o pár sekund pozadu, spustí dvousekundový job znovu, protože server A už skončil a zámek uvolnil. Před během proto proces zabere dvojici (úloha, slot); vyhraje jen první `INSERT`.

Zamítnuto: **jen mutex** (duplicity by se daly pouze zdokumentovat); **jeden vyhrazený plánovací server** (odporuje provozu na více serverech, jediný bod selhání); **zábor v Redisu** (bez persistence se zábory ztratí a historie běhů jsou data pro SQL dotazy).

Dopad: sémantika je **nejvýše jednou** (at-most-once); když supervizor po záboru zemře, slot se znovu nespustí (kapitola 10).

### 5.5 Model spouštění

**Zvoleno: každá spouštěná úloha ve vlastním procesu.** Laravelový `schedule:run` spouští události postupně; joby a closures přes `call()` nebo `job()` běží přímo v jeho procesu, takže desetiminutový job zdrží všechny další a fatální chyba ukončí i zbylé, a příkazy bez `runInBackground()` běží jeden po druhém. Laravel proto pro každou úlohu na řadě spustí `php artisan scheduler:run-task <taskId> <slot>` jako událost na popředí, jejíž příkaz `(… &)` supervizor odpojí a vrátí se hned. `runInBackground()` se nepoužívá: po každé úloze by spustil `schedule:finish`, druhý start frameworku na úlohu a server, který jen volá after-callbacky (5.10); bez něj klesla spotřeba CPU poraženého serveru při 50 úlohách v jedné minutě o 53 % (kapitola 11).

Přínosy: izolace úloh; zámek drží proces, který na práci dohlíží (nutné pro `GET_LOCK`, jehož vlastníkem je spojení); odpovídá crunzu, který také spouští úlohy jako procesy. Cena: framework startuje na každou úlohu a slot na každém serveru jednou (supervizor) a na vítězi ještě jednou (worker) a testy potřebují skutečné procesy.

### 5.6 Udržení zámku během dlouhého jobu

**Zvoleno: supervizor + worker.** `scheduler:run-task` zabírá slot, zamyká a zapisuje výsledek; job spouští v podřízeném procesu `scheduler:execute-job` a během čekání obnovuje zámek v obyčejné smyčce. Nic, co job dělá, tak obnovu nezablokuje; smrt supervizoru zámek uvolní (5.2). Cena je druhý proces a druhý start frameworku na každý běh.

Zamítnuto: **obnova ze `SIGALRM` uvnitř procesu jobu** (PHP spouští obsluhu signálů jen mezi instrukcemi VM; když job visí v dlouhém volání v C, obnova neproběhne a pronájem vyprší; signály navíc zkracují `sleep()` a kolidují s knihovnami používajícími `pcntl_alarm`); **smířit se s tím a zdokumentovat** (u úloh delších než TTL běžný, ne okrajový případ).

### 5.7 Verze

**Zvoleno: nejnovější verze s aktivní podporou.** PHP 8.5, Laravel 13 (zamčeno 13.46), MySQL 9.7 LTS, Redis 8.10, PHPUnit 13, PHPStan 2, ECS 13, Deptrac 4, `symfony/process` 8. Obrazy Dockeru jsou zamčené na přesné verze (`php:8.5.13-cli`, `composer:2.11.3`, `mysql:9.7.4`, `redis:8.10.3`, phpredis 6.3.0), aby lokální běh i CI používaly totéž. PHP 8.5 má aktivní podporu do konce roku 2027; Laravel 13 vyšel v březnu 2026, Laravel 12 dostává od srpna 2026 jen bezpečnostní opravy (do února 2027).

Zadání odkazuje na Laravel 12.x. Z plánovače se používají jen metody, které jsou v obou verzích (`exec()`, `cron()`, `timezone()`, `when()`, `name()`, `appendOutputTo()`), takže návrat na 12 by znamenal hlavně úpravu `composer.json` a ověření testy.

### 5.8 Co se ukládá do sloupce `error`

**Zvoleno: jen název třídy výjimky, návratový kód nebo pevný text přerušeného běhu, nikdy text chyby ani výstup jobu.** Vynucuje to typ: `RunLedger::finish()` přijímá jen `RunFailure`, který jiný text nedokáže nést.

- `"<FQCN> (exit code N)"` – když je posledním řádkem stderr workeru značka `scheduler:failed-job-exception=<FQCN>` (`WorkerProtocol::FAILURE_MARKER`). `ProcessWorker::failureClass()` třídu přijme, jen když projde `RunFailure::isWellFormedClassName()` (ověřeno dřív, než jméno uvidí autoloader), leží mimo `Facades\` (laravelový autoloader fasád by pro neznámé jméno zapsal soubor do cache) a je to existující třída implementující `Throwable`. Doména pak znovu ověří formát, takže libovolný text neprojde ani jinou implementací `Worker`. Anonymní třída se ohlásí jako nejbližší pojmenovaný předek.
- `"exit code N"` – v ostatních případech (fatální chyba, OOM, chybějící nebo nedůvěryhodná značka).
- holý název třídy – selhání v supervizoru po záboru (nedostupný backend mutexu, chyba spuštění workeru), např. `Emorfiq\Mutex\Domain\MutexUnavailable`.
- `"interrupted by shutdown"` – pevný text běhu přerušeného signálem (5.19).

Nedostupná MySQL evidence při startu supervizoru nezapíše nic: supervizor při vytvoření otevírá spojení evidence, takže selže dřív, než zabere slot. Backend mutexu se připojuje až při prvním získání zámku, takže jeho výpadek se zapíše jako `Failed` s `MutexUnavailable` (kapitola 10); chybnou konfiguraci mutexu ale `MutexServiceProvider` odhalí už při sestavení supervizoru.

Podrobnosti jdou jen do PSR-3 logu (`error`): worker zaloguje celou výjimku s výpisem zásobníku (kontext `task`, `slot`, `exception`) dřív, než vypíše značku, a supervizor konec stderr (nejvýše 2 000 znaků, platné UTF-8, bez řídicích znaků C0 a C1 kromě tabulátoru, bez oddělovačů řádků a odstavců U+2028/U+2029, bez řídicích znaků směru textu a bez ANSI sekvencí) jako seznam řádků v kontextu `stderr`, takže job nemůže do logu podvrhnout vlastní záznamy. Důvod: výstup jobu i zprávy výjimek mohou obsahovat tajné údaje (DSN s heslem, tokeny) a tabulka žije dál v zálohách a replikách.

Zamítnuto: ukládat konec stderr tak, jak je (únik tajemství); ukládat ho s redakcí podle vzorů (redakce nikdy nepokryje všechny formáty a dává falešný pocit bezpečí).

### 5.9 Chování supervizoru při chybách zámku a workeru

- **Obnova pronájmu** končí jen při `LockLost` (zámek prokazatelně není držen). `MutexUnavailable` je přechodný výpadek: zaloguje se jednou za sérii chyb, obnova se zkusí v dalším intervalu a zotavení se zaloguje jako `info`.
- **Ztráta zámku během běhu** se zaloguje jako chyba a worker běží dál: přerušit job uprostřed je méně bezpečné než možný překryv (zamítnuto: worker při ztrátě zámku zabít).
- **Neočekávaná výjimka po spuštění workeru, před zápisem výsledku**: supervizor nejdřív zastaví worker, zapíše `Failed` s třídou výjimky a teprve pak uvolní zámek, jinak by se další slot mohl překrýt s osiřelým workerem. Selže-li i tento zápis, chyba zápisu se jen zaloguje (`Task run failure could not be recorded`) a propaguje se původní výjimka. Selže-li samotný zápis výsledku (`finish()`, i `finish(SkippedOverlap)`), výjimka se zaloguje a propaguje a řádek zůstane otevřený.
- **Chyba uvolnění zámku** se zaloguje a nikdy nenahradí zaznamenaný výsledek. **Signál k ukončení** popisuje 5.19.

### 5.10 Slot a hranice minuty

`schedule:run` spočte slot jednou (`ScheduleRun::start()`, když se poprvé sestavuje `Schedule`) a dostanou ho všechny úlohy běhu. Laravel ale o tom, co je na řadě, rozhoduje vlastním, pozdějším `now()`: začal-li by `schedule:run` v 08:00:59 a událost vyhodnotil v 08:01:00, úloha na 08:01 by se spustila se slotem 08:00 a pak znovu se slotem 08:01 a zábor by duplicitu nezachytil. Každá událost proto má filtr `when()` (`ScheduleRun::isStillCurrent()`), který ji přeskočí, pokud se UTC minuta mezitím změnila. Pravidlo je v aplikační vrstvě, aby ho dodržel každý backend (5.17). Filtr může slot i vynechat (událost vyhodnocená jako „na řadě“ v 08:00:59,99 a filtrem v 08:01:00); je to vědomá volba „raději vynechat než zdvojit“ (kapitola 9).

Události běží na popředí a jejich shell supervizor jen odpojí, takže after-callbacky (`after()`, `onSuccess()`) by proběhly hned po spuštění, ne po doběhnutí úlohy, a `schedule:finish` se nespouští vůbec; řešení je nepoužívá. (S `runInBackground()` by je spouštěl `schedule:finish`, který si sestaví vlastní `Schedule` s aktuálním slotem, takže by událost po přechodu minuty nenašel.)

Zamítnuto: slot počítat v každém procesu `scheduler:run-task` z jeho vlastních hodin (dva servery by se mohly neshodnout na minutě a zábor by nefungoval).

### 5.11 Jména zámků v MySQL

- Každé jméno se převádí na `sha1(<databáze> NUL <jméno>)`: zachová rozlišování velikosti písmen (`GET_LOCK` ho nemá), vejde se do 64 znaků a odliší schémata na jednom serveru (jména `GET_LOCK` platí pro celý server).
- `GET_LOCK` je v rámci spojení reentrantní. Jedno spojení proto smí jméno držet jen jednou; držená jména se evidují pro každé PDO spojení (ne instanci `MySqlMutex`), takže druhé získání přes jinou instanci se stejným spojením vrátí `null`. Ke kontrole se volá `isHeld()` jen u dřív drženého zámku stejného jména, takže přerušený dotaz na jiný zámek získání neovlivní; když ten skončí `MutexUnavailable`, skončí jím i získání, protože odhad by mohl stejné jméno zabrat dvakrát.
- Každý `MySqlLock` platí pro právě jedno získání; timeout `acquire()` se zaokrouhluje nahoru na celé sekundy.

### 5.12 Redis mutex

- Každé získání má vlastní 128bitový náhodný token; uvolnění a obnova jsou Lua skripty „porovnej a smaž“ / „porovnej a prodluž“ (`pexpire`), takže vypršelý nebo uvolněný zámek nikdy neovlivní nového držitele.
- TTL je 1 ms až 1 den; `acquire()` čeká s exponenciálním odstupem 10–100 ms. Klíč je `<předpona><jméno>` (předpona `SCHEDULER_REDIS_LOCK_PREFIX`), takže více aplikací může sdílet jeden Redis.
- Vyžaduje vyhrazený klient `\Redis` bez serializeru (se serializerem by se token nikdy neshodoval; konstruktor ho odmítne). phpredis se po přerušeném spojení tiše znovu připojí, takže `MutexUnavailable` nastane jen tehdy, když spojení nelze navázat nebo Redis ohlásí chybu.

### 5.13 Vyhrazená spojení

- Mutex i evidence mají každý **vlastní** spojení, nikdy ne laravelové `DB`: reconnect nebo transakce aplikace nesmí zahodit zámek (`GET_LOCK` patří spojení) a evidence (Infrastructure bez Laravelu) si vynutí vlastní nastavení PDO.
- PDO z `MySqlConnectionFactory`: režim výjimek, skutečné prepared statements, `charset=utf8mb4`, timeout připojení 5 s. `MySqlRunLedger` dostává `\Closure(): \PDO` (kvůli opětovnému připojení) a na každém spojení si vynutí režim výjimek (tichý režim by z chyby udělal `false`, které by se dalo splést s „slot už je zabrán“), skutečné prepared statements a jedním příkazem `SET NAMES utf8mb4, time_zone = '+00:00', autocommit = 1` (bez autocommitu by zábor nikdo jiný neviděl a se spojením by zmizel). `MutexServiceProvider` nastaví spojení MySQL mutexu `SET SESSION wait_timeout = <SCHEDULER_MYSQL_LOCK_WAIT_TIMEOUT>` (výchozí 60 s, pod 10 s odmítne), aby server zámek zmizelého držitele uvolnil po minutě, ne po 8 hodinách.
- Chyba připojení (i selhání `SET SESSION wait_timeout`) je nová výjimka `ConnectionFailed` bez řetězené původní výjimky, protože výpis zásobníku obsahuje argumenty konstruktoru PDO; image má `zend.exception_ignore_args=On` a worker se spouští s `-d zend.exception_ignore_args=1`.
- Timeout čtení: `mysqlnd.net_read_timeout` platí pro spojení, která proces otevře po jeho nastavení. `RunTaskCommand` ho po validaci vstupu a před sestavením supervizoru nastaví na `SCHEDULER_MYSQL_READ_TIMEOUT` (výchozí 15 s, pod 5 s odmítne), takže dotaz evidence nebo obnova MySQL zámku na tiše zaniklém spojení skončí chybou 2006 místo čekání na timeout TCP. `finish()` ji bere jako ztracené spojení a zápis jednou zopakuje (kapitola 10). Worker je samostatný proces a dlouhé dotazy jobů timeout neomezuje; supervizor posílá jen krátké dotazy a `GET_LOCK` s nulovým čekáním.
- TLS: `MYSQL_ATTR_SSL_CA` (stejná proměnná jako u laravelového `DB`) zapne TLS pro spojení evidence i MySQL zámku a `SCHEDULER_MYSQL_SSL_VERIFY` (výchozí `true`) ověřování certifikátu serveru. Redis se přihlašuje uživatelem ACL (`REDIS_USERNAME` + `REDIS_PASSWORD`), bez jména jen heslem; TLS k Redisu podporované není (kapitola 9).
- Redis: timeout připojení 2 s, čtení 5 s (zaseknutý Redis by jinak zablokoval smyčku supervizoru). Odmítnuté `AUTH` nebo `SELECT` (phpredis vrací jen `false`) se převede na `\RedisException`, a tedy na `MutexUnavailable`; jinak by se zamykalo ve špatné databázi.
- `MySqlRunLedger` text selhání i jméno serveru převede na platné UTF-8 a zkrátí na 2 000 znaků jako druhou linii obrany; neplatné UTF-8 by striktní režim MySQL odmítl a běh by zůstal otevřený.

### 5.14 Návratové kódy `scheduler:run-task`

`0` = úspěch nebo přeskočení (očekávaný výsledek na všech serverech kromě jednoho), `1` = selhání, `2` = neplatný vstup. Neočekávanou výjimku supervizor zaloguje s výpisem zásobníku (`Task run aborted`) a příkaz vypíše na stderr jen její třídu, aby ji laravelový handler nezalogoval podruhé. Selhání samotného záboru supervizor zaloguje jako `Task run claim failed` (`error`, kontext `task`, `slot`, `exception`) a výjimku propustí; `Failed` se nezapisuje, protože supervizor nedostal `RunId`, takže tento záznam v logu je jedinou stopou (pokud `INSERT` prošel a ztratila se jen odpověď, zůstane v evidenci otevřený řádek, kapitola 10). `1` vrací i `SkippedShutdown` (5.19): server úlohu nespustil a slot nechal ostatním. Neplatný vstup se ověřuje dřív, než vznikne supervizor a s ním spojení do databáze, aby se do evidence nedostal a chybu validace nepřekryla chyba připojení.

### 5.15 Striktní načítání úloh z konfigurace

`ConfigTaskLoader` odmítne neznámé klíče (překlep v `prevent_overlap` by se jinak tiše ignoroval), chybějící povinné klíče, nesprávné typy (i `null` u `prevent_overlap`), duplicitní id, neznámé pásmo, crontab výraz, který nikdy nenastane, a třídu, která neexistuje, neimplementuje `Job` nebo není instancovatelná. Chyba uvádí cestu, např. `tasks[1].cron is invalid: …`. Tvar, typy, id (i duplicity) a pásmo se kontrolují u všech definic v každém procesu; crontab výraz (kontrola „nikdy nenastane“) a třídu jobu, nejdražší část, ověří registr až při sestavení úlohy (`TaskRegistry::defer()`). Supervizor a worker tak sestaví jen svou úlohu (s 2 000 úlohami 383 → 118 ms na proces) a chyba v jiné úloze je nezastaví, `schedule:run` a `schedule:list` ale sestaví všechny dřív, než cokoli spustí. Úlohy se načítají až při prvním použití registru, takže chybná konfigurace shodí jen příkazy, které registr potřebují (`schedule:run`, `schedule:list`, `scheduler:run-task`, `scheduler:execute-job`): plánování stojí celé, místo aby se jedna úloha potichu nespouštěla. Po neúspěšném načtení kontejner zapomene registr i `LaravelScheduler`, takže další použití načítá znovu, místo aby dostalo prázdný registr.

### 5.16 Výstup workeru

Standardní výstup workeru se zahazuje a ze stderr se v paměti supervizoru drží jen posledních 64 KiB (`ProcessWorker` po každém bloku čistí buffer `symfony/process`), takže paměť nezávisí na tom, kolik job vypíše. Job, který potřebuje něco sdělit, má logovat (PSR-3) nebo zapisovat do vlastního úložiště.

### 5.17 Tvar rozhraní

- **`Mutex` vrací objekt `Lock`, ne `bool`.** Objekt nese identitu vlastníka (token, resp. spojení), takže uvolnit lze jen vlastní zámek a jeden objekt je jedno získání. Zamítnuto: `Mutex::release(LockName)` – vlastnictví by bylo implicitní a snadno by se uvolnil cizí zámek, což je přesně chyba Laravelu.
- **Obsazený zámek je `null`, nedostupný backend je výjimka.** Obsazení je běžný výsledek, výpadek výjimečný stav. Zamítnuto: výjimka pro obsazený zámek (řízení toku výjimkami), `null` pro výpadek (nedá se odlišit od obsazení).
- **Rozhraní nemá parametr TTL.** TTL je vlastnost backendu (MySQL žádné nemá), proto je v konstruktoru `RedisMutex`. Zamítnuto: `acquire(name, ttl)` jako v Laravelu – vnutilo by TTL sémantiku všem backendům.
- **Žádné `synchronized(callable)`.** Supervizor drží zámek přes hranici procesu a sám ho obnovuje; pohodlná obálka se dá doplnit později.
- **`LockName` je hodnotový objekt** se znakovou sadou, kterou zvládne každý backend; validace proběhne na hranici, ne v adaptéru.
- **`Scheduler` má jen `schedule()` a `tasks()`.** Je to port pro deklaraci úloh; co je na řadě, rozhoduje backend (Laravel, crunz). Kontrakt backendu tvoří tři části nezávislé na frameworku: `Scheduler::tasks()` (co plánovat), `ScheduleRun` (slot jednou za průchod a filtr `isStillCurrent()`, 5.10) a `SupervisorCommand` (`scheduler:run-task <id> <slot>`); adaptér nad Laravelem i náčrt nad crunzem (kapitola 7) používají totéž. Zamítnuto: `Scheduler::dueTasks(now)` / vlastní vyhodnocování cronu (znovu by se psalo, co obě knihovny umějí) a plynulé API typu `->daily()->at('08:00')` (crontab zápis je společný jmenovatel knihoven i zadání).
- **`Job::run(JobContext)`** – job dostane úlohu a slot, takže může být idempotentní vůči slotu; závislosti dostává konstruktorem přes `JobFactory`.
- **`JobFactory`, `WorkerLauncher`, `Worker`, `Clock`** jsou porty, díky kterým je aplikační vrstva bez frameworku a supervizor se testuje unit testy s falešnými procesy a časem.
- **`RunLedger::claim()` vrací `?RunId`** – `null` znamená „slot zabral někdo jiný“, ne chybu; `finish()` vyhazuje `RunNotOpen`, protože uzavření neexistujícího nebo uzavřeného běhu je chyba programu, a `\InvalidArgumentException` pro výsledek, který k běhu nepatří.
- **`ScheduledSlot` je UTC minuta jako hodnotový objekt** – jeden kanonický tvar pro argument příkazu, klíč evidence i kontext jobu.

### 5.18 Obalit `symfony/lock` vlastním rozhraním

**Zvoleno: vlastní implementace `Mutex` nad MySQL a Redisem, ne adaptér nad `symfony/lock`.** Adaptér by odpovídal přístupu „vlastní rozhraní, cizí knihovna za ním“ a jako další backend má smysl i do budoucna. Zamítnuto, protože:

- zadání výslovně žádá vlastní mutex;
- MySQL: před verzí 8.2 nabízí `symfony/lock` jen `PdoStore` a `DoctrineDbalStore` se zámkem v tabulce s časem vypršení, tedy model s TTL kritizovaný v kapitole 6. Store nad `GET_LOCK` (`MysqlStore`, `DoctrineDbalMysqlStore`) existuje až od 8.2 a má stejné vlastnosti i omezení jako `MySqlMutex`, takže by přinesl jen další závislost (podle dokumentace komponenty, neověřeno proti jejímu kódu);
- Redis: `RedisStore` funguje v principu stejně jako `RedisMutex`; obnovu během dlouhého jobu řeší oddělení supervizoru od workeru (5.6) bez ohledu na implementaci;
- vlastní rozhraní drží kontrakt z 5.17 (jeden `Lock` = jedno získání, `null` ≠ `MutexUnavailable`); `symfony/lock` má jiný tvar (zámek z továrny s TTL, `acquire()` vracející `bool`, vlastní výjimky), takže by ho adaptér musel napodobit.

Dopad: kdyby se `symfony/lock` v systému už používal (otázka 15), dá se doplnit `SymfonyLockMutex implements Mutex` jako třetí backend v `MutexServiceProvider`; musel by projít sdílenou sadou testů kontraktu.

### 5.19 Ukončení supervizoru signálem

**Zvoleno: při `SIGTERM`, `SIGINT`, `SIGQUIT` nebo `SIGHUP` supervizor zastaví worker, zapíše běh jako `Failed` s pevným textem `interrupted by shutdown` (`RunFailure::interrupted()`), uvolní zámek a skončí kódem 1.** Obsluha signálu v `RunTaskCommand` jen nastaví příznak (`ShutdownFlag`, port `ShutdownSignal`); `SIGTERM` posílají `docker stop` a systemd, `SIGINT` Ctrl+C, `SIGQUIT` Ctrl+\ a některé správce procesů (i `schedule:work`), `SIGHUP` zavření terminálu, a výchozí obsluha každého z nich by supervizor ukončila bez zápisu výsledku. Supervizor příznak čte před záborem, těsně před spuštěním workeru a v každém kroku smyčky (nejpozději po 200 ms). Signál před záborem nechá slot volný pro server, který se nevypíná (varování `Task run skipped: shutdown requested before claim`, `SkippedShutdown`, kód 1); signál mezi záborem a startem workeru worker nespustí a běh se zapíše jako přerušený. Worker, který mezitím skončil úspěšně, si `Succeeded` ponechá; worker, který skončil chybou, se zapíše jako přerušený, protože ho nejspíš ukončil tentýž signál. Varování `Task run interrupted by shutdown` nese i `exit_code` a upravený konec stderr workeru (5.8).

Důvod: bez obsluhy by supervizor zanikl okamžitě, worker by osiřel a mohl by se překrýt s dalším slotem a řádek by zůstal navždy otevřený. Worker se zastavuje dřív, než se uvolní zámek (5.9). Do sloupce `error` jde pevný text: přerušení není výjimka a konstanta v `RunFailure` nenese nic z běhu, takže pravidlo z 5.8 platí dál.

Zamítnuto: **nechat worker doběhnout** (doba na ukončení je omezená, `stop_grace_period`, `TimeoutStopSec`, a delší job by stejně ukončil `SIGKILL` bez zápisu); **uvolnit zámek a nechat řádek otevřený** (nedá se odlišit od běžícího běhu a worker by běžel bez zámku).

Demo: služby `scheduler-1` a `scheduler-2` mají `init: true` (tini sbírá osiřelé procesy), `TINI_KILL_PROCESS_GROUP=1` (signál dostane celá skupina procesů) a `stop_grace_period: 30s`. `schedule:work` po signálu skončí, aniž by čekal na supervizory spuštěné na pozadí, a kontejner by je zabil dřív, než zapíšou výsledek (ověřeno: řádek zůstal otevřený). Příkazem kontejneru je proto [docker/scheduler/work.sh](docker/scheduler/work.sh), který po skončení `schedule:work` počká na všechny procesy `scheduler:run-task`. V produkci platí totéž pro správce služeb: signál má dostat celá skupina procesů a časový limit má pokrýt interval dotazování a zastavení workeru (`symfony/process` čeká až 10 s, pak pošle `SIGKILL`).

## 6. Proč je Laravel mutex nespolehlivý a co dělá vlastní mutex jinak

Laravelové `withoutOverlapping()` a `onOneServer()` ukládají klíč nebo cache lock s TTL (`withoutOverlapping()` má výchozí `expiresAt` 1 440 minut, tj. 24 hodin; `onOneServer()` klíč na událost a minutu s TTL 1 hodina). Body z návrhu (spec §4) a odpověď na každý z nich:

| # | Problém Laravelu | Co dělá toto řešení |
|---|---|---|
| 1 | Zanikne-li proces, který zámek drží nebo ho má uvolnit (SIGKILL, OOM killer, pád serveru; Laravel uvolňuje zámek jen při `SIGTERM`/`SIGINT`/`SIGQUIT` a jen u úloh na popředí), klíč zůstane v cache až do vypršení TTL a úloha se do té doby tiše nespouští. | MySQL: zámek patří spojení a uvolní se okamžitě, jakmile zánik procesu zavře spojení; po pádu serveru (výpadek napájení) nebo přerušení sítě až po `wait_timeout` spojení zámku (`SCHEDULER_MYSQL_LOCK_WAIT_TIMEOUT`, výchozí 60 s). Redis: TTL je 30 s a obnovuje se každých 10 s, takže po pádu se zámek uvolní nejpozději do 30 s. Osiřelý worker zabitého supervizoru ale může běžet dál, takže se může překrýt s během dalšího slotu (kapitola 10). |
| 2 | Job delší než TTL: klíč vyprší uprostřed běhu a spustí se druhá kopie. | MySQL nemá TTL. Redis pronájem obnovuje supervizor v samostatném procesu, takže obnovu nezablokuje ani dlouhé volání v jobu (5.6). Druhé spuštění v témže slotu navíc brání zábor v evidenci (5.4). |
| 3 | Uvolnění je `forceRelease()` (resp. `forget()` u cache bez zámků) – bez kontroly vlastníka. | `Lock::release()` porovná vlastníka (token v Lua skriptu, `IS_USED_LOCK(name) = CONNECTION_ID()` v MySQL); cizí zámek nikdy neuvolní. Objekt zámku platí jen pro jedno získání. |
| 4 | S úložištěm cache `file` nebo `array` se zámek mezi servery nesdílí; ochrana závisí na tom, jaký `CACHE_STORE` má kdo nastavený. | Oba backendy jsou ze své podstaty sdílené (MySQL, Redis); lokální backend neexistuje (`flock()` byl zamítnut). Výběr je explicitní (`SCHEDULER_MUTEX`), nezávislý na cache aplikace. |
| 5 | U úloh na pozadí uvolňuje zámek jiný proces – `schedule:finish`, který si událost znovu dohledá podle jména mutexu v nově sestaveném `Schedule`. Když se definice mezi tím změní (deploy, dynamické argumenty), událost se nenajde a zámek zůstane. | Zámek získává, obnovuje i uvolňuje tentýž proces (supervizor), uvolnění je v `finally`. `schedule:finish` se vůbec nespouští (5.5). |

Navíc proti `onOneServer()`: jeho klíč na minutu žije v cache s TTL a nezanechá stopu. Zábor slotu je zde řádek v MySQL s unikátním klíčem – je trvalý, auditovatelný a zároveň slouží jako historie běhů.

Od Laravelu je beze změny převzato vyhodnocení crontab výrazu včetně časových pásem (a tedy i jeho chování při změně času, viz 10). Spouštění na pozadí převzaté není: supervizor odpojuje vlastní příkaz `(… &)`, ne laravelové `runInBackground()` (5.5).

## 7. Přechod na crunz

Crunz se spouští jedním řádkem v crontabu (`vendor/bin/crunz schedule:run`), načte soubory `*Tasks.php` z adresáře úloh (každý vrací `Crunz\Schedule`) a události na řadě spustí jako samostatné procesy přes `symfony/process`. To odpovídá modelu „jedna úloha = jeden proces `scheduler:run-task`“. Backend nad crunzem by byl jeden soubor úloh, který dodrží kontrakt backendu (5.17). Náčrt (není v repozitáři, neověřený proti konkrétní verzi crunzu); soubor předtím nabootuje Laravel (`bootstrap/app.php`, `Kernel::bootstrap()`):

```php
$run = ScheduleRun::start($app->make(Clock::class)); // slot jednou za průchod
$schedule = new Crunz\Schedule();
foreach ($app->make(Scheduler::class)->tasks() as $task) {
    $schedule->run(PHP_BINARY, ['artisan', SupervisorCommand::NAME, ...SupervisorCommand::arguments($task->id, $run->slot())])
        ->in($app->basePath())->cron($task->cron->toString())->timezone($task->timezone)
        ->when($run->isStillCurrent(...))->description($task->id->toString());
}
return $schedule;
```

- **Co se změní:** přibude tento soubor a konfigurace crunzu (`crunz.yml`, adresář a přípona souborů úloh, výchozí pásmo); `Scheduler` se naváže na implementaci bez laravelového `Schedule` (metody `schedule()` a `tasks()` v `LaravelScheduler` jen delegují na `TaskRegistry`, takže stačí malá třída `CrunzScheduler`) a odpadne registrace přes `callAfterResolving(Schedule::class, …)`; v crontabu `vendor/bin/crunz schedule:run` místo `php artisan schedule:run`.
- **Co se nezmění:** doménové třídy, `TaskSupervisor`, `JobExecutor`, `ScheduleRun`, `SupervisorCommand`, oba mutexy, evidence běhů, příkazy `scheduler:run-task` a `scheduler:execute-job`, definice úloh a hlavně joby. `preventOverlapping()` z crunzu (`symfony/lock`) se nepoužije ze stejného důvodu jako `withoutOverlapping()` (5.1). Makra typu `@daily` crunz řešit nemusí, `CronExpression` je ukládá rozepsaná (4.2).
- **Ověřit proti zvolené verzi:** `Event::timezone()` ve zdrojovém kódu existuje, dokumentace ale popisuje jen globální `timezone`; argumenty předané polem do `Schedule::run()` jsou podle zdrojového kódu escapované přes `symfony/process`.

Výměna nahradí spouštěč, ne běhové prostředí: supervizor i worker dál běží přes `php artisan` s laravelovým kontejnerem a konfigurací. Soubor úloh by nemusel bootovat Laravel, kdyby se registr sestavoval bez frameworku; `ConfigTaskLoader` Laravel nepotřebuje, jen leží ve vrstvě `Infrastructure\Laravel`.

## 8. Shell příkazy (crony) v produkci

**Proč teď jen PHP joby.** Zadání žádá „plánovat a spouštět crony/joby v daný čas“ a převzít crontab zápis. Zápis převzatý je (`CronExpression`), úlohy jsou ale jen PHP třídy: mají typovaný kontrakt, závislosti přes DI, dají se testovat a nehrozí u nich shell injection. Shell příkazy přinášejí otázky, na které bez znalosti produkce není dobrá odpověď (uživatel, adresář a prostředí procesu, výstup, roury a přesměrování).

**Proč by se v produkci hodily.** Při převodu skutečných řádků z crontabů (`php bin/console invoices:send`, `/usr/local/bin/backup.sh`, skripty v jiných jazycích) je obalování každého PHP třídou čistá režie. Úloha typu „shell příkaz“ by převedla řádek 1:1 (výraz + příkaz) a získala všechno, co plánovač přidává: nejvýše jeden běh na slot, zákaz překryvu, obnovovaný zámek a historii.

**Jak by změna vypadala.** Druhý typ úlohy vedle třídy jobu a jedna větev ve workeru, který ho spustí přes `Process`. **Rozhraní `Scheduler` ani `Mutex` se nemění**, supervizor také ne: pracuje jen s návratovým kódem a stderr workeru. Náčrt (není v repozitáři):

```php
final readonly class ShellCommandTask // Domain; ScheduledTask::$job by byl string|ShellCommandTask
{
    /** @param list<string> $command argv bez shellu, např. ['php', 'bin/console', 'invoices:send'] */
    public function __construct(public array $command) {} // odmítne prázdný seznam a prázdné položky
}

// worker (scheduler:execute-job): stávající cesta pro PHP joby zůstane, přibude větev
if ($task->job instanceof ShellCommandTask) {
    $process = new Process($task->job->command, $this->laravel->basePath(), timeout: null);
    return $process->run(fn(string $type, string $out) => fwrite($type === Process::ERR ? STDERR : STDOUT, $out));
}
```

V konfiguraci by klíč `command` byl alternativou ke klíči `job` (právě jeden povinný): `['id' => 'legacy.invoices', 'cron' => '0 6 * * *', 'command' => ['php', 'bin/console', 'invoices:send']]`.

- `list<string>` znamená spuštění bez shellu: žádné rozšiřování proměnných, roury ani shell injection; kdo shell potřebuje, napíše vědomě `['sh', '-c', '…']`.
- U shell příkazu nebude značka s třídou výjimky, evidence uloží jen `exit code N`; stderr půjde do logu jako u jobu.
- Větev musí být ve vrstvě Infrastructure (Deptrac nepovoluje `symfony/process` v Application). Alternativa: větvit už ve `WorkerLauncher` a ušetřit jeden start frameworku, launcher by ale musel znát registr úloh.
- Soubor úloh by se tím stal hranicí důvěry pro spouštění libovolných příkazů na všech serverech, takže potřebuje stejnou ochranu jako nasazovaný kód (kapitola 9).
- Otevřené otázky: uživatel a prostředí procesu, pracovní adresář, maximální doba běhu (kapitola 10), kdo smí shell příkazy přidávat.

## 9. Předpoklady

- **Více aplikačních serverů**, na každém stejná verze kódu a stejná konfigurace úloh; na každém běží `schedule:run` z crontabu (v demu `schedule:work`). Nejvýše jeden běh na slot musí platit napříč nimi.
- **MySQL a Redis jsou k dispozici** všem serverům. MySQL je jeden primární server (ne Galera multi-master) bez poolerů spojení typu ProxySQL mezi aplikací a databází, pokud se používá MySQL mutex. Vyhrazená spojení evidence a zámku se připojují přes `DB_HOST`/`DB_PORT` (volitelně TLS, 5.13) a `DB_SOCKET` ani `DB_URL` neznají. Redis je v privátní síti: TLS k němu podporované není, chrání ho jen heslo, resp. uživatel ACL.
- **Hodiny serverů jsou synchronizované přes NTP** s odchylkou výrazně menší než minuta. Sloty, zábor i jména zámků na tom stojí.
- **Výchozí časové pásmo je UTC** (aplikace, sloty, evidence, výchozí pásmo úloh). Lokální pásmo úlohy je volitelné a má známé chování při změně času (kapitola 10).
- **Raději vynechat než zdvojit**: když běh selže v supervizoru (např. supervizor zemře), slot se automaticky neopakuje. Opakování a upozornění jsou mimo rozsah.
- **Úlohy jsou PHP třídy ve stejném kódu** jako aplikace a mají přístup k jejímu DI kontejneru.
- **Joby smějí běžet libovolně dlouho**; neexistuje globální časový limit (kapitola 10).
- **Model důvěry**: soubor úloh je PHP kód načítaný přes `require` a třídy jobů instancuje aplikace; `scheduler:execute-job` spustí job přímo, bez záboru a zámku. Obojí je pro důvěryhodný kód nasazovaný s aplikací a pro operátory, kteří smějí joby spouštět; nikdy se to nemá vystavit přes UI nebo API jako obecný spouštěč jobů. Demo uživatel databáze má všechna práva na `scheduler` i `scheduler_test`; v produkci mají mít migrace a běh aplikace oddělená práva (kapitola 11) a nasazený kód (release) má být jen pro čtení.
- **Bez pevného termínu**: termín odevzdání stanovený nebyl, takže nic z návrhu nebylo vynecháno kvůli času; rozsah omezují jen vědomé non-goals (adaptér pro crunz, shell příkazy, opakování, upozornění, UI, fronty).
- Prostředí podle inzerátu a úvodního hovoru: PHP 8 + Laravel + Symfony, Docker, CI, Kafka/RabbitMQ.

## 10. Známá omezení

Běhy a zámky:

- **Žádný fencing token.** Když pronájem v Redisu vyprší (dlouhá GC pauza nebo zaseknutí supervizoru, failover Redisu bez persistence), jiný server může stejnou úlohu spustit, zatímco první stále běží. První supervizor zaloguje „lock lost“ a worker záměrně nechá doběhnout. Plně by to řešil jen fencing token ověřovaný cílovým systémem, který job zapisuje.
- **Zabitý supervizor (SIGKILL, OOM) nechá řádek otevřený** (`outcome IS NULL`) navždy; žádný „reaper“ ho neuzavře. Zámek uvolní backend (MySQL hned, když se spojení zavře, po pádu celého serveru nebo přerušení sítě do `SCHEDULER_MYSQL_LOCK_WAIT_TIMEOUT`, výchozí 60 s; Redis do 30 s), osiřelý worker může doběhnout sám. Takový slot se znovu nespustí.
- **Signál k ukončení (`SIGTERM`, `SIGINT`, `SIGQUIT`, `SIGHUP`) běh přeruší** (5.19): supervizor zastaví worker a zapíše `Failed` s textem `interrupted by shutdown`; slot se neopakuje. Pokud správce služeb signál supervizorům nepošle nebo nepočká dost dlouho (v demu 30 s), skončí supervizor jako zabitý (předchozí bod).
- **Ztracená odpověď na zábor**: prošel-li `INSERT` záboru, ale odpověď se ztratila (spojení spadlo, vypršel timeout čtení), supervizor nedostane `RunId`, job nespustí a v evidenci zůstane otevřený řádek bez workeru; slot se znovu nespustí. Ztracenou odpověď na `finish()` řeší opakovaný zápis (níže).
- **Hotová práce bez zapsaného výsledku**: zemře-li supervizor nebo worker poté, co job provedl svůj vedlejší efekt, ale dřív, než se zapsal výsledek, zůstane vedle hotové práce řádek otevřený, resp. `failed`. Automatické opakování takových běhů by práci mohlo zdvojit; zda je job idempotentní, rozhoduje jeho autor (otázka 6).
- **Žádná maximální doba běhu.** Zaseknutý worker drží zámek (a dál ho obnovuje), takže se další sloty úlohy přeskakují jako `skipped_overlap`.
- **Spojení evidence je během jobu nečinné.** Pokud job běží déle než `wait_timeout` MySQL (výchozí 28 800 s; v produkci bývá nastaven nižší), server spojení zavře. `finish()` proto při ztraceném spojení (chyby MySQL 2006, 2013 a 4031) jednou otevře nové spojení se stejným nastavením a zápis zopakuje. Opakování je bezpečné, protože `UPDATE … WHERE id = ? AND outcome IS NULL` mění jen dosud otevřený běh. Selže-li i nové spojení (MySQL v okamžiku zápisu výsledku opravdu neběží), řádek zůstane otevřený. Spadne-li spojení až poté, co server první `UPDATE` provedl, ale před odpovědí, opakovaný zápis už nic nezmění; `finish()` pak řádek přečte, a nese-li přesně zapisovaný výsledek (`outcome` i `error`), skončí bez chyby, jinak ohlásí `RunNotOpen`. `claim()` se po ztrátě spojení neopakuje: vložení mohlo projít a opakování by se pak tvářilo jako „slot už je zabrán“. Spojení MySQL mutexu se to netýká: má vlastní `wait_timeout` (`SCHEDULER_MYSQL_LOCK_WAIT_TIMEOUT`, výchozí 60 s) a obnova zámku každých 10 s ho udržuje aktivní.
- **MySQL mutex**: `GET_LOCK` nefunguje za poolery spojení (ProxySQL) ani na Galera multi-master; přerušené spojení zámek tiše ztratí a supervizor to zjistí až při další obnově. Za ztrátu zámku `MySqlLock` považuje jen ztracené spojení (2006, 2013, 4031); jinou chybu dotazu na vlastnictví hlásí jako `MutexUnavailable` a supervizor obnovu zkusí znovu. Po pádu serveru nebo přerušení sítě se zámek neuvolní okamžitě: server o mrtvém spojení neví, dokud nevyprší jeho `wait_timeout` (`SCHEDULER_MYSQL_LOCK_WAIT_TIMEOUT`, výchozí 60 s); do té doby se další běhy úlohy přeskakují jako `skipped_overlap`. Kratší hodnota zkrátí tuto dobu, ale musí být nejméně 10 s a součet intervalu obnovy a dotazování musí zůstat pod její polovinou (jinak supervizor odmítne start).
- **MySQL mutex z kontejneru je jen pro krátce žijící procesy.** Každý supervizor je samostatný proces a spojení zámku drží aktivní obnovou. Dlouho žijící proces, jehož spojení zámku je nečinné déle než `SCHEDULER_MYSQL_LOCK_WAIT_TIMEOUT`, o spojení přijde a každé další získání zámku skončí `MutexUnavailable` (`LazyMutex` se po úspěšném připojení znovu nepřipojuje).
- **Timeout čtení MySQL platí jen v procesu supervizoru.** `SCHEDULER_MYSQL_READ_TIMEOUT` (výchozí 15 s, 5.13) ukončí dotaz evidence nebo obnovu MySQL zámku, když spojení tiše zaniklo. Pomalou odpověď ale od mrtvého spojení nerozliší: odpoví-li přetížená MySQL později, spojení se zahodí také. U `finish()` následuje jedno nové připojení, `claim()` se neopakuje (úloha v tom slotu neběží). Pomalý, ale živý server přitom mohl `INSERT` záboru provést a potvrdit, jen jeho odpověď do vypršení timeoutu nedorazila: v evidenci pak zůstane řádek s `outcome IS NULL`, ke kterému žádný běh neexistuje, stejně jako u zabitého supervizoru (viz výše), a slot se znovu nespustí. Obnovu zámku, které vyprší timeout, bere `MySqlLock` jako ztrátu zámku (worker běží dál, 5.9). Worker timeout čtení nemá: dotazy jobů, včetně laravelového `DB`, čekají při tichém výpadku sítě na timeout TCP operačního systému. Redis timeout čtení má (5 s).
- **Nedostupná MySQL evidence při startu supervizoru = úloha neběží a nic se nezapíše.** Supervizor je singleton v kontejneru a při vytvoření hned otevírá spojení evidence; nedostupná MySQL skončí výjimkou `ConnectionFailed` z `MySqlConnectionFactory`. Slot se nezabere, do evidence se nic nezapíše a chyba je jen v logu Laravelu a v `storage/logs/scheduler.log`.
- **Nedostupný backend mutexu = úlohy se zámkem neběží, ostatní ano.** Mutex se připojuje až při prvním získání zámku (`LazyMutex`). Úloha se zákazem překryvu slot zabere a skončí jako `Failed` s chybou `Emorfiq\Mutex\Domain\MutexUnavailable`; úloha s `prevent_overlap: false` zámek nepotřebuje a proběhne normálně. Nepovedené připojení se zkusí znovu při dalším získání zámku. Prakticky se to týká Redis mutexu: MySQL mutex používá stejný server jako evidence, takže při výpadku MySQL selže už evidence. Pro úlohy se zámkem je řešení „fail-closed“.
- **Mnoho úloh na řadě v jedné minutě.** `schedule:run` spouští události jednu po druhé, takže pozdější úlohy startují postupně později; události, na které dojde až po konci minuty, filtr `when()` přeskočí bez řádku v evidenci (5.10). Supervizor, který se k MySQL vůbec nepřipojí (např. vyčerpané `max_connections`), chybu jen zaloguje a úloha v tom slotu na tomto serveru neběží (kapitola 11).
- **Zmeškané sloty se nedohánějí.** Pokud v danou minutu neběží žádný plánovač, slot neproběhne (stejně jako v Laravelu); filtr `when()` může slot na hranici minuty vynechat, pokud ho ve stejné minutě nespustí jiný server (5.10). Sloty, zábor i jména zámků předpokládají hodiny synchronizované přes NTP s odchylkou pod minutu.
- **Režim údržby a pozastavený plán.** V režimu údržby (`php artisan down`) nebo po `php artisan schedule:pause` přeskočí Laravel všechny události (`evenInMaintenanceMode()` ani `evenWhenPaused()` řešení nepoužívá). Úlohy tiše neběží, v evidenci po nich nezůstane žádný řádek a zmeškané sloty se nedoženou. Příznak pozastavení leží v cache aplikace, takže s `CACHE_STORE=file` platí jen na serveru, kde byl zadán.
- **Změna času (DST)**: úloha v lokálním pásmu se při přechodu na zimní čas spustí dvakrát (např. 02:30 Europe/Prague odpovídá dvěma různým UTC slotům) a při přechodu na letní čas se vynechá. Je to chování Laravelu; pro úlohy, které musí běžet přesně jednou denně, je doporučené UTC (výchozí).

Provoz a bezpečnost:

- **`storage/logs/scheduler.log`** (výstup supervizorů spuštěných na pozadí) roste bez rotace a vzniká s výchozí umask. Obsahuje chyby validace vstupu, třídu neočekávané výjimky supervizoru a výjimky z doby před jeho vytvořením (např. nedostupná MySQL evidence), které vypíše laravelový handler. Stderr jobů do něj nejde: zachytí ho supervizor a jeho konec zapíše do PSR-3 logu (`storage/logs/laravel.log`, 5.8). V produkci oba soubory rotovat a omezit k nim přístup.
- **Důvěryhodný vstup**: skrytý příkaz `scheduler:execute-job` obejde mutex i evidenci a může ho spustit kdokoli s přístupem do shellu serveru; `SCHEDULER_TASKS_PATH` (soubor úloh se načítá přes `require`) a hodnoty `DB_*` / `REDIS_*` jsou vstup operátora. Model důvěry popisuje kapitola 9.
- **Pre-commit hook spouští celou sadu testů** včetně end-to-end testů se skutečnými procesy (ty samy trvají 20–35 s, celé PHPUnit kolem minuty). Je to záměr: commit nesmí projít s rozbitým tokem mezi procesy.
- Chybějící funkce: opakování neúspěšných běhů, upozornění, UI.

## 11. Provoz

**Dotazy nad evidencí.** Indexy `slot` a `(outcome, slot)` je obslouží bez čtení celé tabulky (na 9,4 milionu řádků např. selhání za 24 h 3,1 s → 3 ms, selhání podle úloh za 7 dní 23–33 s → 0,31 s); dotaz bez omezení času čte celou tabulku.

```sql
SELECT * FROM scheduled_task_runs WHERE outcome IS NULL AND slot < UTC_TIMESTAMP() - INTERVAL 30 MINUTE;  -- otevřené běhy starší než 30 min
SELECT task_id, slot, host, error FROM scheduled_task_runs WHERE outcome = 'failed' AND slot >= UTC_TIMESTAMP() - INTERVAL 1 DAY ORDER BY slot DESC;  -- selhání za 24 h
SELECT task_id, COUNT(*) AS failures FROM scheduled_task_runs WHERE outcome = 'failed' AND slot >= UTC_TIMESTAMP() - INTERVAL 7 DAY GROUP BY task_id ORDER BY failures DESC;  -- selhání podle úloh za 7 dní
SELECT r.* FROM scheduled_task_runs r JOIN (SELECT task_id, MAX(slot) AS slot FROM scheduled_task_runs GROUP BY task_id) l USING (task_id, slot);  -- poslední běh každé úlohy
```

**Retence.** `php artisan scheduler:prune-runs [--days=N] [--batch=N]` smaže běhy se slotem starším než N dní (výchozí `SCHEDULER_RETENTION_DAYS`, 90, 1–36 500) bez ohledu na výsledek: otevřený běh starší než retence dávno neběží. Běhy posledního dne podle hodin databáze nesmaže nikdy, takže ani hodiny serveru jdoucí roky napřed historii nevymažou. Maže po rozsazích primárního klíče v dávkách s autocommitem (`SELECT MIN(id), MAX(id) … WHERE slot < ?`, pak `DELETE … WHERE id >= ? AND id < ? AND slot < ?`). Dávka `SCHEDULER_RETENTION_BATCH_SIZE` (5 000, 100–50 000) je šířka rozsahu id, takže smaže nejvýše tolik řádků, kvůli mezerám v id (každý prohraný zábor spotřebuje id) obvykle méně; po dávce, která nic nesmazala, pokračuje od dalšího starého id (`SELECT MIN(id) … WHERE id >= ? AND slot < ?`), takže starý běh s vysokým id nevynutí procházení všech novějších. Mezi dávkami volitelná pauza `SCHEDULER_RETENTION_PAUSE_MS` kvůli replikám. Neplatné volby i nastavení skončí kódem 2 s jednořádkovou chybou. Naměřeno: 7 milionů řádků za 131 s, dávka v mediánu 85 ms, souběžné zábory nejvýše 190 ms; jediný `DELETE` 5,5 milionu řádků byl naproti tomu jedna 84sekundová transakce s 531 MB binlogu. Úloha `scheduler.prune-runs` (`App\Jobs\Scheduled\PruneRunHistory`) v `config/scheduler-tasks.php` maže denně v 03:15 UTC, plánovač tedy udržuje vlastní historii (při 200 úlohách každou minutu asi 5 s denně).
- Měsíční partitioning (`PARTITION BY RANGE COLUMNS(slot)`, primární klíč `(id, slot)`) zahodí měsíc za 34 ms, ale `finish()` hledá podle `id` ve všech partitions (2,6× pomaleji), partitions je třeba zakládat dopředu a jejich DDL bere metadata lock. Vyplatí se až při milionech řádků denně.
- Pozdější změna typu sloupce velkou tabulku kopíruje (97 s na 9,4 milionu řádků, souběžný zábor čekal 89 s, déle než timeout čtení supervizoru, a mohl nechat otevřený řádek). Na velké tabulce proto DDL přes gh-ost nebo pt-online-schema-change; typy jsou tedy zvolené hned (`ascii_bin`, `VARCHAR` místo ENUM).

**Práva.** Běh aplikace potřebuje v MySQL jen `SELECT`, `INSERT`, `UPDATE` a `DELETE` na `scheduled_task_runs` (funkce zámků `GET_LOCK`, `IS_USED_LOCK` a `RELEASE_LOCK` žádné právo nevyžadují; joby mají vlastní potřeby); migrace má spouštět jiný uživatel s právy na DDL. Uživateli ACL v Redisu stačí `~<předpona>* +select +set +get +eval +del +pexpire` (skripty uvolnění a obnovy volají `GET`, `DEL` a `PEXPIRE`; `+select` jen při `REDIS_DB` jiném než 0), což ověřuje integrační test.

**Procesy.** Každá úloha na řadě znamená na každém serveru supervizor (start Laravelu asi 100 ms CPU), na vítězi i worker. Opcache pro CLI (`opcache.enable_cli=1`, `opcache.file_cache=<adresář>`, `opcache.file_cache_only=1`) start zkrátí na 41 ms a start poraženého supervizoru ze 109 na 52 ms; s `opcache.validate_timestamps=0` musí mít každé nasazení vlastní (zapisovatelný) adresář cache, nebo se musí při nasazení smazat. `php artisan config:cache` ušetří dalších 5 ms na proces. Měření tohoto řešení (50 úloh v jedné minutě, CPU kontejneru): bez `schedule:finish` (5.5) poražený server 28,0 → 13,2 s, vítěz 42 → 27–31 s; supervizor se souborem 2 000 úloh 383 → 118 ms (5.15).

**Kapacita.** `max_connections` MySQL ≥ pooly aplikace + 2 × souběžné úlohy s MySQL mutexem (evidence + zámek), resp. 1 × s Redisem + joby, které používají databázi + servery × úlohy na řadě za minutu (krátká spojení supervizorů, i poražených) + rezerva. Výchozích 151 stačí asi na 70 souběžných úloh s MySQL mutexem, ve větším měřítku je vhodnější Redis mutex. Paměť: asi 66 MB (PSS) na běžící úlohu (supervizor + worker) navíc k paměti jobu, 200 souběžných úloh tedy asi 13 GB.

## 12. Otázky pro vývojáře

Provoz a infrastruktura:

1. Kolik je reálně aplikačních serverů a jak se nasazují (VM s crontabem, kontejnery, Kubernetes)? Pokud Kubernetes, zvažovali jste místo plánovače v každém podu `CronJob` s `concurrencyPolicy: Forbid`?
2. Jak je nastavená persistence Redisu (RDB/AOF) a failover (Sentinel, Cluster)? Podle toho by se volilo, zda má být výchozí MySQL, nebo Redis mutex.
3. Je mezi aplikací a MySQL ProxySQL nebo jiný pooler, případně Galera / Group Replication v multi-primary režimu? Oboje rozbíjí `GET_LOCK`.
4. Jak dlouho běží nejdelší úlohy a jaký je v produkci `wait_timeout` MySQL? Evidence se po zavření nečinného spojení jednou znovu připojí a proces supervizoru má timeout čtení (`SCHEDULER_MYSQL_READ_TIMEOUT`, výchozí 15 s, kapitola 10), takže ho spojení, které tiše zahodí firewall nebo NAT, nezablokuje. Stačí 15 s i v nejpomalejších chvílích databáze? A mají se dlouhé dotazy jobů ve workeru, který timeout čtení nemá, chránit jinak (TCP keepalive, nastavení sítě)?
5. Jsou hodiny serverů synchronizované přes NTP a s jakou přesností?

Úlohy:

6. Jsou stávající joby idempotentní, nebo spoléhají na to, že poběží přesně jednou? Je pro ně přijatelné „raději vynechat než zdvojit“?
7. Kolik je řádků ve stávajících crontabech a jsou to PHP příkazy, nebo i shell skripty? Podle toho by se vyplatila podpora shell příkazů (kapitola 8).
8. Mají některé úlohy běžet v lokálním čase (Europe/Prague) a jak se má chovat úloha naplánovaná na 02:30 při změně času?
9. Potřebují úlohy maximální dobu běhu, opakování po selhání nebo dohánění zmeškaných slotů?

Data a monitoring:

10. Kdo bude historii běhů číst a stačí výchozí retence 90 dní (kapitola 11)? Budou potřeba další dotazy, a tedy indexy?
11. Kam posílat upozornění na neúspěšné běhy a na běhy, které zůstaly otevřené?
12. Je přijatelné, že evidence obsahuje jen třídu výjimky a podrobnosti jsou jen v logu? Aplikační logy přitom zprávy výjimek a výpisy zásobníku (worker) i očištěný konec stderr (supervizor) dostávají. Kdo vlastní podrobnou diagnostiku, kdo má k logům přístup, jaká je jejich retence a kam se sbírají?
13. Je přijatelné chování „fail-closed“: při nedostupném backendu mutexu se úloha se zákazem překryvu nespustí a v evidenci skončí jako `Failed` (`MutexUnavailable`), zatímco úlohy bez zákazu překryvu běží dál; při nedostupné MySQL evidence se nespustí nic a chyba je jen v logu? Alternativou je spouštět při výpadku mutexu i úlohy se zákazem překryvu („fail-open“), případně zapisovat selhání evidence jinam.

Architektura:

14. Neměly by joby místo workerových procesů vykonávat fronty (Kafka/RabbitMQ)? Plánovač by pak jen publikoval zprávu „úloha X, slot Y“ a zábor slotu by zůstal stejný; ztratila by se ale přímá vazba zámku na běh jobu.
15. Je přechod na crunz reálný plán, nebo jen pojistka? Používá se jinde v systému `symfony/lock`, se kterým by se tento mutex mohl sjednotit?
16. Odpovídá rozdělení na Domain / Application / Infrastructure a jmenný prostor `Emorfiq\` konvencím ve vašem kódu?

## 13. Kvalita

- **ECS** (EasyCodingStandard 13): sady PSR-12, PER-CS, `common`, `cleanCode`, `standaloneLine` a navíc rizikové fixery `declare_strict_types`, `strict_comparison`, `strict_param`, `final_class` a další (viz [ecs.php](ecs.php)).
- **PHPStan 2** na úrovni 10 s bleeding edge, `phpstan-strict-rules`, `phpstan-deprecation-rules`, `phpstan-phpunit` a Larastanem; bez baseline a bez ignorovaných chyb ([phpstan.neon](phpstan.neon)).
- **Deptrac 4** hlídá vrstvy a závislosti modulů ([deptrac.yaml](deptrac.yaml), pravidla v kapitole 3); s `--fail-on-uncovered` neprojde ani závislost na knihovně, která nemá vlastní vrstvu.
- **PHPUnit 13** se třemi sadami ([phpunit.xml](phpunit.xml)); varování, notices, rizikové testy, upozornění na zastaralé API (deprecations) i neočekávaný výstup testu jsou chyba:
  - `unit` – doména a aplikační vrstva s testovacími náhražkami (`InMemoryMutex`, `InMemoryRunLedger`, `FakeClock`, `FakeWorkerLauncher`), bez služeb;
  - `integration` – MySQL a Redis mutex, evidence běhů, laravelové zapojení a příkazy proti skutečné MySQL a Redisu z Dockeru (testovací databáze `scheduler_test`, před během `migrate:fresh`; `tests/bootstrap.php` ho odmítne spustit, pokud se připojení nepřeloží právě na `scheduler_test`, a testovací `MySqlConnections`, přes které testy mažou tabulky, se k jiné databázi nepřipojí);
  - `end-to-end` – skutečný `php artisan schedule:run`, včetně dvou souběžných běhů, které musí každou úlohu spustit jednou za slot (obojí s MySQL i Redis mutexem, `SCHEDULER_MUTEX` předaný procesům), a výběru úloh: test vygeneruje soubor úloh pro aktuální minutu a ověří, že proběhnou jen úlohy, na které přišla řada v UTC a v pásmu `Asia/Tokyo`;
  - `tests/Contract/Mutex/MutexContractTestCase` není samostatná sada, ale společná abstraktní třída testů kontraktu `Mutex`: v sadě `unit` ji dědí test `InMemoryMutex`, v sadě `integration` testy MySQL a Redis mutexu.
- **`make check`** (`composer check`) spouští postupně `composer validate --strict`, ECS, PHPStan, Deptrac a PHPUnit. Aktuálně 524 testů (počet asercí se mírně liší podle průběhu end-to-end testů). CI (GitHub Actions, [.github/workflows/ci.yml](.github/workflows/ci.yml)) spouští totéž v Dockeru.
- **Git hooky** v `.githooks/` (zapíná je `make setup`): `pre-commit` spouští celý `composer check` v Dockeru, `commit-msg` vynucuje Conventional Commits (typy `feat|fix|refactor|perf|style|test|docs|build|ops|chore`, volitelný scope, malé písmeno, bez tečky, předmět nejvýše 72 znaků, po prázdném řádku tělo s vysvětlením u všech typů kromě `chore`; `fixup!` a `squash!` commity tělo nepotřebují, u `amend!` se kontroluje nová zpráva, kterou nese, a `Merge …` a `Revert …` se nekontrolují).
- **Pravidla kódu**: `declare(strict_types=1)` ve všech PHP souborech v repozitáři, včetně převzatých laravelových konfigurací, `routes/console.php`, `artisan` a `tools/bin/commit-msg`. ECS kontroluje všechny soubory `.php` v repozitáři (`src/`, `app/`, `tests/`, `tools/`, `config/`, `routes/`, `database/migrations/`, `bootstrap/app.php`, `bootstrap/providers.php` a `ecs.php`) a vynucuje v nich `declare(strict_types=1)`; dva soubory bez přípony, `artisan` a `tools/bin/commit-msg`, ECS neumí načíst. PHPStan kontroluje všechny tyto soubory včetně obou souborů bez přípony, kromě převzatých `config/app.php` a `config/database.php`: ty bez úprav laravelového kódu neprojdou pravidlem `arrayFilter.strict` (volání `array_filter()` bez callbacku), a tak jsou z analýzy vynechané místo výjimek v konfiguraci PHPStanu. Kvůli `ecs.php` PHPStan prohledává zdrojové kódy php-cs-fixeru přibalené v ECS (`scanDirectories`, jen pro vyhledání tříd). Třídy `final` (a `readonly`, kde to jde), komentáře jen tam, kde kód nemůže vyjádřit důvod. Postup vývoje byl TDD: nejdřív padající test, pak implementace. Stručné pokyny pro vývoj (příkazy, pravidla vrstev, commity) jsou v [AGENTS.md](AGENTS.md) a v `AGENTS.md` modulů.

## 14. Použití AI

Řešení jsem vytvořil s nástrojem Claude Code (Anthropic). Použil jsem ho k rešerši, k diskusi nad návrhem, k implementaci i k revizím. Pracovní soubory jsem v repozitáři nechal záměrně, aby byl postup dohledatelný:

- návrh: [docs/superpowers/specs/2026-12-03-scheduler-mutex-design.md](docs/superpowers/specs/2026-12-03-scheduler-mutex-design.md);
- implementační plán: [docs/superpowers/plans/2026-12-03-scheduler-mutex.md](docs/superpowers/plans/2026-12-03-scheduler-mutex.md);
- pokyny pro agenty: [AGENTS.md](AGENTS.md) (načítá ho [CLAUDE.md](CLAUDE.md)) a `AGENTS.md` v obou modulech;
- trailery `Co-Authored-By` v commitech.

Revize:

- Revize dělaly samostatné relace AI, tedy noví agenti bez kontextu hlavní relace.
- Po každém commitu proběhla revize kódu a bezpečnostní revize, po každém kole oprav opakovaná revize a na konci čtyři revize celé větve (jedna s modelem Claude Opus, tři s modelem Claude Fable). Potom jsem nechal udělat ještě jednu samostatnou revizi celého řešení; její nálezy jsem posoudil a opravil, co bylo potřeba.
- Každý nález jsem posoudil a rozhodl jsem, zda a jak ho opravit. Opravy jsem zapracoval do původních commitů (fixup a autosquash).

Moje rozhodnutí:

- všude nejnovější verze s aktivní podporou (5.7);
- vlastní mutex obalující každou úlohu místo laravelového mutexu (varianta B z návrhu, 5.1);
- MySQL `GET_LOCK` i Redis za jedním rozhraním (5.2);
- zábor každého běhu s historií jen v MySQL (5.4);
- každá spouštěná úloha ve vlastním procesu, rozdělená na supervizor a worker (5.5, 5.6);
- evidence ukládá jen název třídy výjimky, návratový kód nebo pevný text přerušeného běhu, protože výstup jobů může obsahovat tajné údaje (5.8);
- pracovní soubory AI zůstávají v repozitáři kvůli transparentnosti;
- vývoj jen v Dockeru, TDD a DDD, PHPStan na nejvyšší úrovni, ECS a Conventional Commits s fixup a autosquash.

Návrhy AI, které jsem nepřijal nebo změnil:

- První návrh počítal s PHP 8.3. Požadoval jsem nejnovější verze s aktivní podporou, proto PHP 8.5 a Laravel 13 místo odkazovaného 12; stejné pravidlo jsem uplatnil na MySQL, Redis a PHPUnit.
- AI doporučila podporovat vedle tříd jobů i shell příkazy. Zvolil jsem jen třídy jobů a chtěl jsem, aby rozšíření pro produkci bylo zdokumentované (kapitola 8).
- AI doporučila ukládat konec stderr s redakcí tajných údajů. Rozhodl jsem se ukládat jen třídu výjimky a návratový kód (5.8).
- Revize novými agenty bez kontextu po každém commitu a dodatečné revize s modelem Claude Fable jsem do postupu přidal sám.

Každé části řešení rozumím a dokážu ji obhájit; úvahy za ní zaznamenávají kapitoly 5, 10, 11 a 12.
