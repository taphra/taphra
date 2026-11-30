<?php
// IndexController lives in the global namespace because the fixture app uses classmap loading.
// Taphra framework classes are aliased into scope via 'use' so IDEs and static
// analysis tools resolve them correctly.

use Taphra\Config;
use Taphra\DatabaseConnection;
use Taphra\SqlQuery;
use Taphra\Criteria;
use Taphra\Queue\Queue;
use Taphra\Cache\Cache;
use Taphra\Cache\CacheRules;
use Taphra\Session;
use Taphra\Cookie;
use Taphra\Validator;
use Taphra\Lock\Lock;
use Taphra\Lock\LockType;
use Taphra\Email;
use Taphra\Request;

class IndexController extends TestappController {

  public function beforeAction() {
    parent::beforeAction();
    $this->viewTitle = "";
  }


  // OBSOLETE: one-time 0.9.0 migration script — rewrote all app htaccess files.
  // Not applicable to modern Taphra; no new-API equivalent.
  //
  //  public function testupdate090() {
  //    $appsPath = dirname(APP_PATH . "..");
  //    $dirContent = scandir($appsPath);
  //    foreach($dirContent as $k => $content) {
  //      $path = $appsPath .'/'. $content;
  //      if (in_array($content,array(".","..","taphra","test","vendor",".git",".svn"))) continue;
  //      if (is_dir($path) && is_readable($path)) {
  //        $htAccess = $path . "/Static/htaccess";
  //        if (is_writable($htAccess)) {
  //          $fileContent = file_get_contents($htAccess);
  //          $fileContent = str_replace("?url","?__Uu__",$fileContent);
  //          if (!file_put_contents($htAccess,$fileContent)) {
  //            echo  "Could not make change to .htaccess file. Please make sure it's writeable then call update again. Exiting.\n";
  //            return false;
  //          }
  //        } else {
  //          echo  "$htAccess is not writeable. Please make sure it's writeable then call update again. Exiting.\n";
  //          return false;
  //        }
  //      }
  //    }
  //  }


  public function testurl() {
    return Request::fromGet('url', 'no url param provided');
  }


  public function filelock() {
    $l = Lock::getLock("TestingThisThing", LockType::File);
    if (!$l) {
      return "Can't get file lock";
    }
    vd($l);
    sleep(30);
    $l = Lock::releaseLock("TestingThisThing", LockType::File);
    vd($l);
  }


  public function dblock() {
    $l = Lock::getLock("TestingThisThing", LockType::Database);
    pr($l);
    sleep(3);
    $l = Lock::releaseLock("TestingThisThing", LockType::Database);
    pr($l);
  }


  public function title() {
    // Unchanged — public controller properties become locals in the template automatically.
    $this->viewTitle = "Title of page";
    $this->food = "nachos";
    $this->render();
  }


  public function index() {
    // [OLD] Direct DatabasesConfigManager usage:
    //   $cm = DatabasesConfigManager::getInstance();
    //   $connData = $cm->get('relational_db');
    //   $cm->set('relational_db.user', 'another_user');
    //
    // New: use the Config facade (dot-notation, same YAML structure):
    $current = Config::get('databases.relational_db.user');
    pr($current);

    // Runtime override — sets in-memory only, not persisted to YAML:
    Config::set('databases.relational_db.user', 'another_user');
    return Config::get('databases.relational_db.user');
  }


  public function testgetconfig() {
    // [OLD] DatabasesConfigManager::getInstance() + individual set() calls to define
    //       a DB connection at runtime. This pattern is now done via Config::set():
    Config::set('databases.test_db.type',     'mysql');
    Config::set('databases.test_db.host',     '127.0.0.1');
    Config::set('databases.test_db.port',     '3306');
    Config::set('databases.test_db.user',     'root');
    Config::set('databases.test_db.password', '');

    $connData = Config::get('databases.test_db');
    pr($connData);
  }


  public function datasave() {
    // [OLD] Build connection with DatabasesConfigManager then new UserDataStore('test_db').
    // New: Config::set() first, then pass the connection name to the DataStore:
    Config::set('databases.test_db.type',     'mysql');
    Config::set('databases.test_db.host',     '127.0.0.1');
    Config::set('databases.test_db.port',     '3306');
    Config::set('databases.test_db.user',     'root');
    Config::set('databases.test_db.name',     'pages');
    Config::set('databases.test_db.password', '');

    $user = new UserDataStore('test_db');
  }


  /**
   * Demonstrates defining a DB connection at runtime then loading it.
   * The old bug: creating a second DatabasesConfigManager instance lost the
   * config set in the first. Config is now a singleton facade — no instance
   * management needed.
   */
  public function newbug1() {
    // [OLD] new DatabasesConfigManager() + set() → DatabaseConnection::load("legacy_db")
    //       Two separate instances meant the second never saw the first's data.
    //
    // New: Config::set() writes to the shared config registry; load() can find it:
    Config::set('databases.legacy_db.type',     'mysql');
    Config::set('databases.legacy_db.host',     '127.0.0.1');
    Config::set('databases.legacy_db.port',     '3306');
    Config::set('databases.legacy_db.user',     'root');
    Config::set('databases.legacy_db.name',     'legacy_db');
    Config::set('databases.legacy_db.password', '');

    $dbConn = DatabaseConnection::load("legacy_db");
    pr($dbConn);
  }


  /**
   * Demonstrates declaring and using DataStore relations.
   * The old magic chaining (->link() / ->socialUsers() fluent on find result)
   * was never fully implemented. Modern relations are declared as methods on the
   * DataStore class using hasOne/hasMany/belongsTo/belongsToMany.
   */
  public function linkfind() {
    // [OLD — never fully implemented]:
    //   $user->find("id=1")->socialUsers();
    //   $user->find("id=1")->socialUsers()->find("id>1");
    //   $user->link("SocialUsers","id","=","id")->find("id>1");
    //
    // New: declare the relation on UserDataStore (already done there):
    //
    //   class UserDataStore extends AppDataStore {
    //       public function socialUsers(): array {
    //           return $this->hasMany(SocialUserDataStore::class, 'user_id');
    //       }
    //   }
    //
    // Then use:
    $user = new UserDataStore();
    $user->read(1);                    // load active record for user id=1
    $socialUsers = $user->socialUsers(); // returns all SocialUser rows for this user
    pr($socialUsers);

    // For filtered results, add conditions after fetching via find():
    $users = (new UserDataStore())->find("id>1");
    pr($users);
  }


  public function bug129() {
    // Still valid — raw connection query:
    $dbConn = DatabaseConnection::load("relational_db");
    $res = $dbConn->query("SELECT * FROM users WHERE id=0");
    pr($res);
  }


  /**
   * Validation examples.
   */
  public function validation() {
    // Demonstrate validation — POST to this URL to exercise the validators.
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
      echo "POST to /index/validation with email, name, age, role, password, confirm fields.";
      return;
    }

    // Quick validation via controller helper (fails → 422 JSON or flash+redirect):
    // Request::only() whitelists the fields before passing to validate().
    $data = $this->validate(Request::only(['email', 'name', 'age', 'role']), [
      'email'    => 'required|email',
      'name'     => 'required|min:2|max:100',
      'age'      => 'integer|min:18',
      'role'     => 'in:admin,editor,viewer',
    ]);
    // Only 'email', 'name', 'age', 'role' are in $data — no unvetted keys.
    pr($data);

    // Manual validator when you need to inspect errors yourself:
    $v = Validator::make(Request::only(['email', 'password', 'confirm']), [
      'email'    => 'required|email',
      'password' => 'required|min:8',
      'confirm'  => 'required|confirmed:password',
    ]);
    if ($v->validate()->fails()) {
      pr($v->errors());
      return;
    }
    pr(Request::only(['email', 'password']));
  }


  /**
   * Routing examples.
   * Routes in Taphra are declared in app/Config/routes.yml, not in PHP.
   */
  public function routing() {
    // Routes are defined in app/Config/routes.yml, for example:
    //
    //   /users:
    //     GET:  Users/index
    //     POST: Users/create
    //
    //   /users/:id:
    //     GET:    Users/show
    //     PUT:    Users/update
    //     DELETE: Users/destroy
    //
    // Route groups with shared prefix + middleware:
    //
    //   use Taphra\Http\RouteGroup;
    //   $api = new RouteGroup('/api/v1', ['auth', 'throttle']);
    //   $api->get('/users', 'ApiUsers/index')
    //       ->post('/users', 'ApiUsers/create');
    //   Router::addRouteGroup($api);
    //
    // List all registered routes:  php taphra route:list
    echo "See app/Config/routes.yml for route definitions.";
  }


  public function migrations() {
    // Migrations live in app/Database/Migrations/ and are run via:
    //   php taphra migrate
    //   php taphra migrate:rollback
    //
    // Example of a migration file generated by `php taphra make:migration create_posts`:
    //
    //   public function up(SchemaBuilder $schema): void {
    //       $schema->create('posts', function ($t) {
    //           $t->id();
    //           $t->string('title');
    //           $t->text('body')->nullable();
    //           $t->string('status', 20)->default('draft')->index();
    //           $t->timestamps();
    //       });
    //   }
    //   public function down(SchemaBuilder $schema): void {
    //       $schema->dropIfExists('posts');
    //   }
    echo "See app/Database/Migrations/ and `php taphra migrate`.";
  }


  /**
   * Cookie examples.
   */
  public function cookies() {
    // Write (secure defaults: HttpOnly, SameSite=Lax):
    Cookie::set('theme', 'dark', time() + 86400 * 30);

    // Read with default:
    $theme = Cookie::get('theme', 'light');
    echo "theme: " . htmlspecialchars($theme) . "<br>";

    // Check + delete:
    if (Cookie::has('theme')) {
      Cookie::delete('theme');
    }

    // Override security defaults for specific cookies:
    Cookie::configSecure(true, true, 'Strict');
    Cookie::set('session_hint', 'abc', time() + 3600);
  }


  /**
   * Flash data / session examples.
   */
  public function flashdata() {
    Session::start();

    // Store a flash message (read-once on next request):
    Session::set('flash_success', 'Record saved.');
    Session::set('flash_error',   'Something went wrong.');

    // Old input repopulation after a failed form POST:
    Session::set('_old_input', Request::POST());

    // Read in the next request (then call delete to remove):
    $success = Session::get('flash_success');
    Session::delete('flash_success');

    // The global helper old('field') reads _old_input automatically:
    // echo $html->text('email', old('email'));

    // Session ID regeneration (do on login to prevent fixation):
    Session::regenerateId();

    pr([
      'flash_success' => $success,
      'session_id'    => session_id(),
    ]);
  }


  /**
   * Form builder examples.
   */
  public function forms() {
    // Forms are typically rendered in views. This method demonstrates the API inline.
    // In a real controller you would do: $this->helpers = ['html']; $this->render();
    // and use $html in the template. See app/Helpers/AppHelper for setup.
    echo "<!-- form builder demo -->\n";

    // Inside a view:
    //
    //   echo $html->formOpen('/users', 'POST');        // includes CSRF token
    //   echo $html->text('name',  null, ['class' => 'form-control']);
    //   echo $html->text('email', null, ['class' => 'form-control', 'type' => 'email']);
    //   echo $html->select(
    //       ['name' => 'role'],
    //       ['admin' => 'Admin', 'editor' => 'Editor', 'viewer' => 'Viewer']
    //   );
    //   echo $html->textarea('bio', null, ['rows' => 4]);
    //   echo $html->checkbox('active', '1');
    //   echo $html->submit('Save');
    //   echo $html->formClose();
    //
    // Bind a row to auto-fill fields:
    //   $html->bind($user->getRow());
    //   echo $html->text('name');    // value from bound row
    //
    // Show validation errors inline:
    //   $html->setErrorTemplate('<span class="text-danger">%s</span>');
    //   echo $html->text('email');   // appends error if present
  }


  /**
   * Send an email using a template.
   */
  public function email() {
    // API unchanged — still chained:
    $email = new Email();
    $result = $email->htmlTemplate("welcome", ["customerName" => "Simon"])
                ->subject("Subject of email")
                ->from("sender@example.com")
                ->to("recipient@example.com")
                ->send();
    pr($result);
  }


  /**
   * Queue an email for background delivery.
   */
  public function emailq() {
    // Clear the queue first:
    $q = new Queue;
    $q->clear(Config::get("app.email.queueName"));

    // Queue via Email::queue() — still the same chained API:
    $email = new Email();
    $result = $email->htmlTemplate("welcome", ["customerName" => "Simon"])
                ->subject("Subject of email")
                ->from("sender@example.com")
                ->to("recipient@example.com")
                ->queue();
    pr($result);
  }


  /**
   * Process the email queue.
   * Prefer `php taphra queue:work <channel>` in production.
   * This controller action is a one-off flush for cron-triggered scenarios.
   */
  public function processemailq() {
    // [OLD] Queue::processJobs($queueName) — legacy static dispatcher.
    //
    // New: use the built-in queue worker from the CLI:
    //   php taphra queue:work emails
    //   php taphra queue:work --connection=default --tries=3
    //
    // Email::queue() serializes the Email object; queue:work calls
    // Email::processQueue($serialized) to deserialize and send.
    //
    // For a one-off flush from a controller (e.g. a cron-triggered action):
    $q    = Queue::connection('default');
    $name = Config::get("app.email.queueName");
    // timeout=1: return after 1 second if no job is available (non-blocking for web).
    while ($job = $q->pull($name, 1)) {
      Email::processQueue($job->getPayload());
      $q->done($job->getId());
    }
  }


  public function testsqlbuilder() {
    // Still valid — SqlQuery fluent builder API unchanged:
    $dbConn = DatabaseConnection::load("users");
    $query  = new SqlQuery($dbConn);
    $query->select("*")
          ->from("users")
          ->join("social_users", "social_users.user_id=users.id");
    $results = $query->fetch(true);
    pr($results);
  }


  public function testsqlinsert() {
    // Still valid:
    $dbConn = DatabaseConnection::load("users");
    $query  = new SqlQuery($dbConn);
    $query->insert("users", [
      "email"     => "email1@example.com",
      "firstname" => "User",
      "lastname"  => "One",
    ]);
    $query->execute();
  }


  public function testactiverecord() {
    // Still valid — set()/save() active record API unchanged:
    $user = new UserDataStore('users');
    $user->resetRecord();
    $user->set("email",     "user2@example.com");
    $user->set("last_ip",   "89.15.90.66");
    $user->set("firstname", "Someone");
    $user->set("lastname",  "Something");
    $user->save();
  }


  public function testquery() {
    // Still valid — direct connection query:
    $dbConn = DatabaseConnection::load("users");
    $res    = $dbConn->query("SELECT * FROM users WHERE id=1");
    pr($res);
  }


  public function findcount() {
    $dbConn = DatabaseConnection::load("users");
    $res    = $dbConn->query("SELECT COUNT(*) FROM users WHERE id=1");
    pr($res);
  }


  public function findcount2() {
    // Old version just instantiated a DataStore with no action.
    // New: use the static helpers on DataStore:
    $count = (new UserDataStore('users'))->find(['active' => 1]);
    pr(count($count));

    // Or via the query builder aggregate:
    // $count = (new DataStoreQueryBuilder(new UserDataStore('users')))->count();
  }


  public function testcrit() {
    $user  = new UserDataStore();
    $crit1 = new Criteria("lastname", 'IN', ["jack", "john", "o'neil"]);
    $crit1->add("date_created", ">", "2011-01-01 11:00:00");
    pr($user->find($crit1));
  }


  /**
   * DataStore API tour — converted and annotated.
   */
  public function testdatastore() {
    $user = new UserDataStore();

    // ── Find by array conditions ──────────────────────────────────────────
    pr($user->find(["id" => 1]));
    pr($user->find());

    // ── Update ────────────────────────────────────────────────────────────
    pr($user->update(["id=" => 1], ["email" => 'sender@example.com', "date_created" => "2012-05-12 11:00:00"]));

    // ── Save from array (insert when no id) ───────────────────────────────
    $user->resetRecord();
    pr($user->save(["email" => 'recipient@example.com', "date_created" => "2012-05-12 11:00:00"]));

    // ── Active record set/save ─────────────────────────────────────────────
    $user->resetRecord();
    $user->set("email",     "user1@example.com");
    $user->set("last_ip",   "89.15.90.66");
    $user->set("firstname", "Someone");
    $user->set("lastname",  "Something");
    $user->save();
    pr($user->getActiveRecord());

    // ── Delete ────────────────────────────────────────────────────────────
    pr($user->delete(["id=" => 3]));

    // ── Criteria ──────────────────────────────────────────────────────────
    pr($user->find(new Criteria("`firstname` LIKE '%moh%'")));
    pr($user->find("`firstname` LIKE '%moh%'"));

    // Array conditions — string + key=>op+value
    pr($user->find(["`firstname` LIKE '%moh%'", "email=" => "sender@example.com"]));

    // Cached find (ttl = 30 s)
    $cacheRules = new CacheRules(false, 30);
    pr($user->find(["`firstname` LIKE '%moh%'", "email=" => "sender@example.com"], false, false, false, false, false, $cacheRules));

    // Simple criteria
    $crit = new Criteria("lastname", 'like', '%amt%');
    pr($user->find($crit));

    // Two conditions with AND
    $crit1 = new Criteria("lastname", 'like', '%amt%');
    $crit1->add("date_created", ">", "2011-01-01 11:00:00");
    pr($user->find($crit1));

    // Embedded AND/OR (parenthesis-delimited)
    $crit1 = new Criteria("lastname", 'like', '%amt%');
    $crit1->add("date_created", ">", "2011-01-01 11:00:00");
    $crit2 = new Criteria("firstname", 'like', '%moh%', Criteria::CONNECTOR_OR);
    $crit2->add("date_created", ">", "2011-01-01 11:00:00");
    $crit2->add($crit1);
    pr($user->find($crit2));

    // Combined: complex Criteria + string
    $crit1 = new Criteria("lastname", 'like', '%amt%');
    $crit1->add("date_created", ">", "2011-01-01 11:00:00");
    $crit2 = new Criteria("firstname", 'like', '%moh%', Criteria::CONNECTOR_OR);
    $crit2->add("date_created", ">", "2011-01-01 11:00:00");
    $crit2->add($crit1);
    pr($user->find([$crit2, "email=" => "sender@example.com"]));

    // Operator-aware array keys
    pr($user->find(["id>" => 12]));

    // NULL handling
    $user->find(["pwd" => null]);     // WHERE pwd IS NULL
    $user->find(["pwd" => 'null']);   // WHERE pwd = 'null'
    $user->find(["pwd" => '=null']);  // WHERE pwd = '=null'

    // BETWEEN
    $user->find(["id between"  => [1, 5]]);
    $user->find(["id    Between " => [1, 5]]);

    // Subquery via SqlQuery::raw() (still the current API):
    $user->find(["id in " => SqlQuery::raw("SELECT id FROM social_users")]);

    // Limit, order
    $user->find("id>1", 1, 0, 'id', 'ASC');

    // Read single record by primary key
    $user->read(1);
    pr($user->getActiveRecord());

    // ── Relations ─────────────────────────────────────────────────────────
    // [OLD — never implemented]: $user->socialUser()->find("id>1")
    //                            $user->link(...)->find(...)
    //                            $user->push()   (cascade-save related models)
    //
    // New: declare hasOne/hasMany on the DataStore class, then:
    $user->read(1);
    $socialUsers = $user->socialUsers();   // calls the hasOne declared in UserDataStore
    pr($socialUsers);

    // Cascade delete (replaces the planned push/attach):
    // $user->cascadeDelete(['id' => 1]);   // deletes user + all declared hasMany relations

    // ── Static convenience helpers ─────────────────────────────────────────
    $single = UserDataStore::findById(1);
    pr($single);

    $admin = UserDataStore::firstWhere(['role' => 'admin']);
    pr($admin);

    $active = UserDataStore::all(['active' => 1]);
    pr($active->toArray());

    // Paginated (reads ?page from $_GET automatically):
    $page = UserDataStore::paginate(20);
    pr($page->toArray());

    // ── Limit / Order on find ──────────────────────────────────────────────
    // first() / last() return a single row (no count argument — use ->filter() or array_slice for N items).
    pr($user->find()->first());
    pr($user->find()->last());
    pr($user->find()->all());   // all() is an alias for toArray()
  }


  public function redis() {
    // [OLD] RedisCacheDataStore no longer exists.
    //       Use the Cache layer with backend set to 'redis' in app/Config/app.yml:
    //
    //   app:
    //     cache:
    //       type: redis
    //       host: 127.0.0.1
    //       port: 6379
    //
    // Then use the standard Cache API — the backend is transparent:
    $cache = Cache::getInstance();
    $cache->write("key1", "hi there", 3600);
    echo $cache->read("key1");
    $cache->delete("key1");
  }


  public function rediscache() {
    // Still valid:
    $cache = Cache::getInstance();
    $cache->write("a key", 100, 3000);
    $found = false;
    echo $cache->read("a key", $found);
    $cache->delete("a key");
  }


  public function sessions() {
    // Still valid — Session facade API unchanged:
    Session::start();
    Session::set("key1", "1000000");
    Session::set("key2", "Hi");
    echo Session::get("key1");
    // Session::delete("key1");
    // vd(Session::get("key1"));
    // vd(Session::destroy());
  }


  public function clearcache() {
    // Still valid — clears the current app's Filecache directory.
    $cache = Cache::getInstance();
    $cache->clear();
  }

}
