package contract

import (
	"reflect"
	"strings"
	"testing"
)

// jsonNames collects the JSON key of every field of t and of the types it
// holds, so a secret can't slip into site.list's result unnoticed.
func jsonNames(t reflect.Type, into map[string]bool) {
	switch t.Kind() {
	case reflect.Pointer, reflect.Slice:
		jsonNames(t.Elem(), into)
	case reflect.Struct:
		for i := range t.NumField() {
			f := t.Field(i)
			into[strings.Split(f.Tag.Get("json"), ",")[0]] = true
			if f.Tag.Get("secret") != "" {
				into["secret:"+f.Name] = true
			}
			jsonNames(f.Type, into)
		}
	}
}

func TestSiteListIsAReadWithNoSecrets(t *testing.T) {
	d, ok := Lookup("site.list")
	if !ok || d.Kind != KindRead || d.Audited {
		t.Fatalf("site.list = %+v", d)
	}
	names := map[string]bool{}
	jsonNames(reflect.TypeOf(d.Result), names)
	for _, bad := range []string{"password_hash", "users", "deploy_key", "deploy_key_fingerprint", "env", "cache_user_hash"} {
		if names[bad] {
			t.Errorf("site.list's result has a %q field", bad)
		}
	}
	for n := range names {
		if strings.HasPrefix(n, "secret:") {
			t.Errorf("site.list's result has a secret field (%s)", n)
		}
	}
	if !names["workers"] || !names["aliases"] {
		t.Errorf("names = %v, want workers and aliases", names)
	}
}
