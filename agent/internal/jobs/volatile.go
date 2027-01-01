package jobs

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"reflect"

	"github.com/mjood10tn/zimam/agent/contract"
)

// A job's params are in spec.json until it ends, and that is on disk. A
// field tagged volatile:"true" never gets there: Submit leaves it empty in
// spec.json and puts its value in a file of its own on /run, a tmpfs, which
// the runner reads once and deletes before the handler starts.

// volatileFields returns the string fields in v tagged volatile:"true", in
// declaration order. It looks into structs and pointers to them; contract's
// TestVolatileFields refuses the tag anywhere else.
func volatileFields(v reflect.Value) []reflect.Value {
	if v.Kind() == reflect.Pointer {
		v = v.Elem() // invalid, so without fields, for a nil pointer
	}
	if v.Kind() != reflect.Struct {
		return nil
	}
	var fields []reflect.Value
	for i := range v.NumField() {
		if v.Type().Field(i).Tag.Get("volatile") == "true" {
			fields = append(fields, v.Field(i))
		} else {
			fields = append(fields, volatileFields(v.Field(i))...)
		}
	}
	return fields
}

// encodeParams encodes p for spec.json with its volatile fields empty, and
// returns their values. p is as before when it returns.
func encodeParams(p contract.Params) (params json.RawMessage, values []string, err error) {
	fields := volatileFields(reflect.ValueOf(p))
	for _, f := range fields {
		values = append(values, f.String())
		f.SetString("")
	}
	params, err = json.Marshal(p)
	for i, f := range fields {
		f.SetString(values[i])
	}
	return params, values, err
}

// storeVolatile writes a new job's volatile values, before its unit starts.
// The job already has its state, so whatever ends the job deletes the file,
// also after a crash. There is no temporary file to leave behind: nothing
// reads this one before the unit starts.
func (m *Manager) storeVolatile(ctx context.Context, id contract.JobID, values []string) error {
	if len(values) == 0 {
		return nil
	}
	data, err := json.Marshal(values)
	if err != nil {
		return err
	}
	unlock, err := m.lockJob(ctx, id)
	if err != nil {
		return err
	}
	defer unlock()
	st, err := m.readState(id)
	if err != nil {
		return err
	}
	// A job that ended meanwhile has had its file deleted already.
	if st.final() {
		return fmt.Errorf("job %s ended before it started", id)
	}
	if err := os.MkdirAll(m.Paths.JobSecretsDir(), 0o700); err != nil {
		return err
	}
	f, err := os.OpenFile(m.Paths.JobSecrets(id), os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	_, err = f.Write(data)
	return errors.Join(err, f.Close())
}

// takeVolatile deletes the job's file of volatile values and puts them back
// into p, which was decoded from spec.json.
func (m *Manager) takeVolatile(id contract.JobID, p contract.Params) error {
	fields := volatileFields(reflect.ValueOf(p))
	if len(fields) == 0 {
		return nil
	}
	gone := &contract.AgentError{Code: contract.ErrInternal, Message: "The access token is gone. Deploy again."}
	data, err := os.ReadFile(m.Paths.JobSecrets(id))
	if errors.Is(err, fs.ErrNotExist) {
		return gone
	}
	if err := errors.Join(err, os.Remove(m.Paths.JobSecrets(id))); err != nil {
		return err
	}
	// json's own error could quote the file.
	var values []string
	if json.Unmarshal(data, &values) != nil || len(values) != len(fields) {
		return gone
	}
	for i, f := range fields {
		f.SetString(values[i])
	}
	return nil
}
