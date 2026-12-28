package identity

import (
	"strings"
	"testing"
)

func TestIdentityRoundTripsAndOpensSealedPasswords(t *testing.T) {
	id, err := New()
	if err != nil {
		t.Fatal(err)
	}

	if len(id.UUID) != 36 || id.UUID[14] != '4' || strings.ToLower(id.UUID) != id.UUID {
		t.Fatalf("not a version 4 UUID: %s", id.UUID)
	}

	if !strings.HasPrefix(id.PublicPEM(), "-----BEGIN PUBLIC KEY-----") {
		t.Fatal("the public key must be PKIX PEM, which PHP's openssl_pkey_get_public() reads")
	}

	loaded, err := Load(id.UUID, id.PrivatePEM())
	if err != nil {
		t.Fatal(err)
	}

	sealed, err := Seal(&id.Key.PublicKey, "p@ss word")
	if err != nil {
		t.Fatal(err)
	}

	plain, err := loaded.Open(sealed)
	if err != nil || plain != "p@ss word" {
		t.Fatalf("Open() = %q, %v", plain, err)
	}

	if plain, err := loaded.Open(""); err != nil || plain != "" {
		t.Fatal("an empty password is no password")
	}

	other, _ := New()

	if _, err := other.Open(sealed); err == nil {
		t.Fatal("another gateway opened the password")
	}

	if _, err := loaded.Open("cleartext"); err == nil {
		t.Fatal("an unsealed password was accepted")
	}

	if _, err := Load(id.UUID, "junk"); err == nil {
		t.Fatal("a junk key was loaded")
	}
}
