package config

import (
	"log/slog"
	"strings"
	"testing"
)

func TestToWebSocketURL(t *testing.T) {
	cases := map[string]string{
		"https://app.example.com":       "wss://app.example.com/agent",
		"http://10.0.0.5:8080":          "ws://10.0.0.5:8080/agent",
		"https://app.example.com/agent": "wss://app.example.com/agent",
		"wss://app.example.com/agent":   "wss://app.example.com/agent",
	}
	for in, want := range cases {
		got, err := toWebSocketURL(in)
		if err != nil {
			t.Fatalf("%s: unexpected error %v", in, err)
		}
		if got != want {
			t.Errorf("%s -> %s, want %s", in, got, want)
		}
	}

	if _, err := toWebSocketURL("ftp://nope"); err == nil {
		t.Error("expected an error for a non-http(s)/ws scheme")
	}
}

func TestLoadRequiresURLAndToken(t *testing.T) {
	t.Setenv("MYMATE_URL", "")
	t.Setenv("MYMATE_AGENT_TOKEN", "")
	if _, err := Load(); err == nil {
		t.Error("expected an error when MYMATE_URL/TOKEN are unset")
	}

	t.Setenv("MYMATE_URL", "https://app.example.com")
	t.Setenv("MYMATE_AGENT_TOKEN", "mma_abc")
	cfg, err := Load()
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if cfg.ServerURL != "wss://app.example.com/agent" {
		t.Errorf("ServerURL = %s", cfg.ServerURL)
	}
}

func TestLoadFallsBackToTheConfigFile(t *testing.T) {
	// Env unset, values only in the file (the Windows-service path).
	t.Setenv("MYMATE_URL", "")
	t.Setenv("MYMATE_AGENT_TOKEN", "")
	path := t.TempDir() + "/agent.env"
	t.Setenv("MYMATE_AGENT_CONFIG", path)

	if err := WriteFile("https://app.example.com", "mma_tok", "winbox"); err != nil {
		t.Fatalf("WriteFile: %v", err)
	}

	cfg, err := Load()
	if err != nil {
		t.Fatalf("Load with a config file: %v", err)
	}
	if cfg.ServerURL != "wss://app.example.com/agent" || cfg.Token != "mma_tok" || cfg.Name != "winbox" {
		t.Errorf("got %+v", cfg)
	}
}

func TestEnvWinsOverTheConfigFile(t *testing.T) {
	path := t.TempDir() + "/agent.env"
	t.Setenv("MYMATE_AGENT_CONFIG", path)
	if err := WriteFile("https://file.example.com", "file_tok", ""); err != nil {
		t.Fatalf("WriteFile: %v", err)
	}
	t.Setenv("MYMATE_URL", "https://env.example.com")
	t.Setenv("MYMATE_AGENT_TOKEN", "env_tok")

	cfg, err := Load()
	if err != nil {
		t.Fatalf("Load: %v", err)
	}
	if cfg.ServerURL != "wss://env.example.com/agent" || cfg.Token != "env_tok" {
		t.Errorf("env should win, got %+v", cfg)
	}
}

// Containers (RouterOS, docker) are configured purely through env, with no config file at all.
func TestLoadOptionalEnvForContainers(t *testing.T) {
	t.Setenv("MYMATE_AGENT_CONFIG", t.TempDir()+"/does-not-exist.env")
	t.Setenv("MYMATE_URL", "https://app.example.com")
	t.Setenv("MYMATE_AGENT_TOKEN", "mma_abc")
	t.Setenv("MYMATE_AGENT_NAME", "Site A router")
	t.Setenv("MYMATE_AGENT_LOG", "debug")
	t.Setenv("MYMATE_AGENT_INSECURE", "yes")

	cfg, err := Load()
	if err != nil {
		t.Fatalf("Load: %v", err)
	}
	if cfg.Name != "Site A router" || cfg.LogLevel != slog.LevelDebug || !cfg.InsecureTLS {
		t.Errorf("optional env not applied, got %+v", cfg)
	}
}

// Only TLS with the certificate checked tells the agent it's really talking to its server. The
// agent uses this to decide whether a remote upgrade can be trusted.
func TestUnverifiedTransport(t *testing.T) {
	cases := []struct {
		url      string
		insecure bool
		why      string // "" = verified
	}{
		{"wss://app.example.com/agent", false, ""},
		{"ws://app.example.com/agent", false, "isn't encrypted"},
		{"ws://10.0.0.5:8080/agent", false, "isn't encrypted"},
		{"wss://app.example.com/agent", true, "MYMATE_AGENT_INSECURE"},
		{"ws://app.example.com/agent", true, "isn't encrypted"},
		// A server on this machine's loopback: nothing on the network can get in between.
		{"ws://127.0.0.1:9091/agent", false, ""},
		{"ws://[::1]:9091/agent", false, ""},
		{"wss://127.0.0.1/agent", true, ""},
		// But only a literal loopback address. A name can resolve to anything.
		{"ws://localhost:9091/agent", false, "isn't encrypted"},
		{"ws://127.0.0.1.example.com/agent", false, "isn't encrypted"},
		{"://nonsense", false, "can't be read"},
	}
	for _, c := range cases {
		got := (&Config{ServerURL: c.url, InsecureTLS: c.insecure}).UnverifiedTransport()
		if (c.why == "") != (got == "") || !strings.Contains(got, c.why) {
			t.Errorf("%s (insecure=%v) = %q, want %q", c.url, c.insecure, got, c.why)
		}
	}

	// And through Load, as an agent is actually configured.
	t.Setenv("MYMATE_AGENT_CONFIG", t.TempDir()+"/does-not-exist.env")
	t.Setenv("MYMATE_AGENT_TOKEN", "mma_abc")
	t.Setenv("MYMATE_AGENT_INSECURE", "")
	for raw, verified := range map[string]bool{"https://app.example.com": true, "http://app.example.com": false} {
		t.Setenv("MYMATE_URL", raw)
		cfg, err := Load()
		if err != nil {
			t.Fatalf("Load(%s): %v", raw, err)
		}
		if got := cfg.UnverifiedTransport(); (got == "") != verified {
			t.Errorf("%s: UnverifiedTransport = %q, want verified=%v", raw, got, verified)
		}
	}
}
