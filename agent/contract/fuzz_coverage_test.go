package contract

import (
	"encoding/json"
	"go/ast"
	"go/parser"
	"go/token"
	"io/fs"
	"maps"
	"reflect"
	"slices"
	"strings"
	"testing"
)

// checked is a value that validates itself.
type checked interface{ Validate() error }

var checkedType = reflect.TypeFor[checked]()

// validates reports whether t or *t has Validate.
func validates(t reflect.Type) bool {
	return t.Kind() != reflect.Interface && (t.Implements(checkedType) || reflect.PointerTo(t).Implements(checkedType))
}

// scalar reports whether t holds one text or number.
func scalar(t reflect.Type) bool {
	return t.Kind() == reflect.String || t.ConvertibleTo(reflect.TypeFor[int64]())
}

// fuzzedTypes are the contract types with a Validate that a Fuzz target
// reaches, by name. FuzzCommandParams reaches what a request or a command's
// params hold, and FuzzNamedTypes each text and number, also of a result.
func fuzzedTypes() map[string]reflect.Type {
	found := map[string]reflect.Type{}
	seen := map[reflect.Type]bool{}
	var walk func(t reflect.Type, all bool)
	walk = func(t reflect.Type, all bool) {
		if seen[t] {
			return
		}
		seen[t] = true
		if t.PkgPath() == reflect.TypeFor[Request]().PkgPath() && validates(t) && (all || scalar(t)) {
			found[t.Name()] = t
		}
		switch t.Kind() {
		case reflect.Struct:
			for i := range t.NumField() {
				walk(t.Field(i).Type, all)
			}
		case reflect.Pointer, reflect.Slice, reflect.Array:
			walk(t.Elem(), all)
		case reflect.Map:
			walk(t.Key(), all)
			walk(t.Elem(), all)
		}
	}
	walk(reflect.TypeFor[Request](), true)
	for _, d := range All() {
		walk(reflect.TypeOf(d.Params()), true)
	}
	for _, d := range All() {
		walk(reflect.TypeOf(d.Result), false)
	}
	return found
}

// The targets fuzzedTypes speaks for, and the request decoder's: without one
// of them this package's tests don't build.
var _ = []func(*testing.F){FuzzDecodeRequest, FuzzCommandParams, FuzzNamedTypes}

// TestFuzzCoverage fails when a type in this package has a Validate that no
// Fuzz target reaches (R10-D4).
func TestFuzzCoverage(t *testing.T) {
	fuzzed := fuzzedTypes()
	declared := map[string]bool{}
	pkgs, err := parser.ParseDir(token.NewFileSet(), ".", func(fi fs.FileInfo) bool { return !strings.HasSuffix(fi.Name(), "_test.go") }, 0)
	if err != nil {
		t.Fatal(err)
	}
	for _, file := range pkgs["contract"].Files {
		for _, decl := range file.Decls {
			fn, ok := decl.(*ast.FuncDecl)
			if !ok || fn.Recv == nil || fn.Name.Name != "Validate" {
				continue
			}
			recv := fn.Recv.List[0].Type
			if star, ok := recv.(*ast.StarExpr); ok {
				recv = star.X
			}
			declared[recv.(*ast.Ident).Name] = true
		}
	}
	if len(declared) < 100 {
		t.Fatalf("found only %d types with a Validate", len(declared))
	}
	for _, name := range slices.Sorted(maps.Keys(declared)) {
		if fuzzed[name] == nil {
			t.Errorf("no Fuzz target reaches %s.Validate: no command's params hold one", name)
		}
	}
}

// paramSeeds are params the commands accept, for the fuzzer to change. Each
// command gets every one of them.
var paramSeeds = []string{
	`{}`,
	`{"name":"shop"}`,
	`{"id":"offsite"}`,
	`{"plan":"nightly"}`,
	`{"job":"01JBQZ3V5T8XK2M4N6P7R9S0AB"}`,
	`{"job":"01JBQZ3V5T8XK2M4N6P7R9S0AB","from_offset":4096}`,
	`{"change":"01JBQZ3V5T8XK2M4N6P7R9S0AB"}`,
	`{"version":"8.4"}`,
	`{"version":"1.0.0"}`,
	`{"major":"24"}`,
	`{"scope":"server"}`,
	`{"scope":"site","name":"shop"}`,
	`{"scope":"security"}`,
	`{"at":"now"}`,
	`{"enabled":true,"window_start":"03:00","window_hours":4}`,
	`{"channel":"pre-release"}`,
	`{"id":"offsite","type":"s3","s3":{"endpoint":"https://s3.example.com","region":"eu-central-1","bucket":"zimam-backups","prefix":"prod","access_key_id":"AKIA","secret_access_key":"secret/key+="}}`,
	`{"id":"box","type":"sftp","sftp":{"host":"box.example.com","port":23,"user":"u123","path":"zimam","host_key_fingerprint":"SHA256:` + strings.Repeat("a", 43) + `"},"encryption_password":"` + strings.Repeat("p", 43) + `","encryption_salt":"` + strings.Repeat("s", 43) + `"}`,
	`{"id":"nightly","destination":"offsite","sites":["shop"],"databases":["s_shop_main"],"panel":true,"schedule":"weekly mon 03:30","retention":{"keep_last":7,"keep_daily":7,"keep_weekly":4,"keep_monthly":6}}`,
	`{"plan":"nightly","since":"20261123T033000Z"}`,
	`{"plan":"nightly","backup":"20261123T033000Z"}`,
	`{"undo":true}`,
	`{"plan":"nightly","backup":"20261123T033000Z","part":"files-shop","site":"shop"}`,
	`{"plan":"nightly","backup":"20261123T033000Z","part":"db-s_shop_main","site":"shop","database":"s_shop_main","overwrite":true}`,
	`{"site":"shop"}`,
	`{"site":"shop","database":"s_shop_main"}`,
	`{"site":"shop","password":"` + strings.Repeat("p", 43) + `"}`,
	`{"jails":[{"name":"sshd","enabled":true,"max_retry":5,"find_time":600,"ban_time":3600},{"name":"zimam-panel","enabled":true,"max_retry":5,"find_time":600,"ban_time":3600},{"name":"zimam-site-auth","enabled":false,"max_retry":10,"find_time":600,"ban_time":600}],"ignore":["203.0.113.0/24"]}`,
	`{"jail":"sshd","address":"203.0.113.7"}`,
	`{"rules":[{"id":"app","action":"allow","proto":"tcp","port_from":8080,"port_to":8090,"from":["203.0.113.0/24","2001:db8::/32"]}]}`,
	`{"enabled":true,"restrict_origin":true}`,
	`{"password_auth":false,"root_login":"prohibit-password","ports":[22,2222],"max_auth_tries":6,"login_grace_seconds":120}`,
	`{"source":"journal.php-8.4"}`,
	`{"source":"site.nginx-access","name":"shop"}`,
	`{"source":"site.nginx-access","name":"shop","archive":"access.log-20261025-1761350400.gz","direction":"back","offset":4096,"limit":200,"search":"error 500"}`,
	`{"source":"journal.system","direction":"forward","cursor":"s=abc;i=1","priority":3}`,
	`{"retention_days":14,"audit_retention_days":365,"site_cap_bytes":5368709120}`,
	`{"name":"shop","scheduler":true,"jobs":[{"id":"backup","schedule":"0 3 * * mon-fri","command":"php artisan backup:run","enabled":true}]}`,
	`{"name":"shop","workers":[{"id":"queue","kind":"laravel-queue","processes":2,"memory_mb":512,"connection":"redis","queues":["high","default"],"tries":3,"timeout":60,"sleep":3,"max_time":3600,"backoff":5},{"id":"horizon","kind":"custom","processes":1,"command":"php artisan horizon"}]}`,
	`{"name":"shop","worker":"queue"}`,
	`{"name":"shop","commit":"` + strings.Repeat("a", 40) + `","script":"npm ci\nnpm run build","composer":true,"trigger":"manual","keep_releases":5}`,
	`{"name":"shop","release":"20261123033000-abcdef0"}`,
	`{"name":"shop","repository":"octo/app","branch":"release/1.2","rotate_key":true}`,
	`{"name":"shop","content":"APP_ENV=production\n"}`,
	`{"name":"shop","php_version":"8.4"}`,
	`{"name":"shop","domain":"shop.example.com","type":"php","php_version":"8.4","aliases":["shop.example.net","www.shop.example.com"],"redirect_aliases":true}`,
	`{"name":"shop","aliases":["shop.example.net","www.shop.example.com"],"redirect":true}`,
	`{"name":"shop","drop_databases":true}`,
	`{"name":"shop","force_https":true,"hsts":{"max_age":2592000,"include_subdomains":true},"headers_preset":true,"block_risky_functions":true,"restrict_to_site_folder":true,"ip_allow":["10.0.0.0/8"],"ip_deny":["10.1.0.0/16"],"password_protection":{"enabled":true,"users":[{"username":"alice","password_hash":"$2y$12$` + strings.Repeat("a", 53) + `"}]}}`,
}

// Every command accepts a seed, so its Validate is fuzzed past its first
// refusal.
func TestEveryCommandAcceptsASeed(t *testing.T) {
	for _, d := range All() {
		if !slices.ContainsFunc(paramSeeds, func(s string) bool {
			p := d.Params()
			return DecodeStrict([]byte(s), p) == nil && p.Validate() == nil
		}) {
			empty, _ := json.Marshal(d.Params())
			t.Errorf("%s accepts none of paramSeeds; its params are %s", d.Name, empty)
		}
	}
}

// Every seed is one some command accepts: one that a changed rule refuses
// would no longer lead the fuzzer anywhere.
func TestEverySeedIsAccepted(t *testing.T) {
	for _, s := range paramSeeds {
		if !slices.ContainsFunc(All(), func(d Descriptor) bool {
			p := d.Params()
			return DecodeStrict([]byte(s), p) == nil && p.Validate() == nil
		}) {
			t.Errorf("no command accepts %s", s)
		}
	}
}
