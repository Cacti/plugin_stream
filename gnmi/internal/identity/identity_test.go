/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

package identity

import (
	"crypto"
	"crypto/rsa"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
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

func TestSealKeepsAPasswordOnlyThisGatewayCanOpen(t *testing.T) {
	id, err := New()
	if err != nil {
		t.Fatal(err)
	}

	sealed, err := id.Seal("NokiaSrl1!")
	if err != nil || !strings.HasPrefix(sealed, SealedPrefix) {
		t.Fatalf("Seal() = %q, %v", sealed, err)
	}

	if plain, err := id.Open(sealed); err != nil || plain != "NokiaSrl1!" {
		t.Fatalf("Open() = %q, %v", plain, err)
	}

	if empty, err := id.Seal(""); err != nil || empty != "" {
		t.Fatalf("Seal(\"\") = %q, %v", empty, err)
	}
}

// Cacti checks the proof with openssl_verify() and SHA-256.
func TestProofIsForOneAPIKeyAndUUID(t *testing.T) {
	id, err := New()
	if err != nil {
		t.Fatal(err)
	}

	proof, err := id.Proof("cacti_stream_token")
	if err != nil {
		t.Fatal(err)
	}

	signature, err := base64.StdEncoding.DecodeString(proof)
	if err != nil {
		t.Fatal(err)
	}

	hash := sha256.Sum256([]byte("cacti_stream_token"))
	message := sha256.Sum256([]byte(id.UUID + "\nsha256:" + hex.EncodeToString(hash[:])))

	if err := rsa.VerifyPKCS1v15(&id.Key.PublicKey, crypto.SHA256, message[:], signature); err != nil {
		t.Fatal(err)
	}
}
