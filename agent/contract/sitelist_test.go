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

// An empty command is a real answer here (a disabled cron job, a worker whose
// script is gone), so site.list's schema must take it; a newline still fails.
func TestSiteListAllowsAnEmptyCommandButNoNewline(t *testing.T) {
	w := jsonValue(t, SiteSummaryWorker{ID: "ws", Kind: WorkerCustom, Processes: 1}).(map[string]any)
	w["command"] = ""
	job := SiteSummaryCronJob{ID: "off", Schedule: "5 * * * *"}
	if !schemaAccepts(t, jsonValue(t, SiteSummaryWorker{}.JSONSchema()), w) {
		t.Errorf("worker with an empty command refused: %v", w)
	}
	if !schemaAccepts(t, jsonValue(t, SiteSummaryCronJob{}.JSONSchema()), jsonValue(t, job)) {
		t.Errorf("cron job with an empty command refused: %+v", job)
	}
	w["command"] = "a\nb"
	if schemaAccepts(t, jsonValue(t, SiteSummaryWorker{}.JSONSchema()), w) {
		t.Errorf("worker with a newline accepted: %v", w)
	}
	job.Command = "a\nb"
	if schemaAccepts(t, jsonValue(t, SiteSummaryCronJob{}.JSONSchema()), jsonValue(t, job)) {
		t.Errorf("cron job with a newline accepted: %+v", job)
	}
}
