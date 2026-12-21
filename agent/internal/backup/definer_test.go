package backup

import (
	"bytes"
	"compress/gzip"
	"errors"
	"io"
	"strconv"
	"strings"
	"testing"
	"testing/iotest"
)

func filtered(t *testing.T, in string) string {
	t.Helper()
	out, err := io.ReadAll(newDefinerFilter(strings.NewReader(in)))
	if err != nil {
		t.Fatal(err)
	}
	return string(out)
}

func TestDefinerFilterRemovesEachForm(t *testing.T) {
	cases := []struct{ name, in, want string }{
		{"view", "/*!50001 CREATE ALGORITHM=UNDEFINED */\n/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */\n", "/*!50001 CREATE ALGORITHM=UNDEFINED */\n/*!50013 SQL SECURITY DEFINER */\n"},
		{"invoker view", "/*!50001 CREATE ALGORITHM=UNDEFINED */\n/*!50013 DEFINER=`root`@`localhost` SQL SECURITY INVOKER */\n", "/*!50001 CREATE ALGORITHM=UNDEFINED */\n/*!50013 SQL SECURITY INVOKER */\n"},
		{"trigger",
			"DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`s_shop`@`127.0.0.1`*/ /*!50003 TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.x=1 */;;\nDELIMITER ;\n",
			"DELIMITER ;;\n/*!50003 CREATE*/ /*!50003 TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.x=1 */;;\nDELIMITER ;\n"},
		{"event",
			"DELIMITER ;;\n/*!50003 SET time_zone = 'SYSTEM' */ ;;\n/*!50106 CREATE*/ /*!50117 DEFINER=`root`@`localhost`*/ /*!50106 EVENT `e` ON SCHEDULE EVERY 1 HOUR DO SET @a=1 */ ;;\nDELIMITER ;\n",
			"DELIMITER ;;\n/*!50003 SET time_zone = 'SYSTEM' */ ;;\n/*!50106 CREATE*/ /*!50106 EVENT `e` ON SCHEDULE EVERY 1 HOUR DO SET @a=1 */ ;;\nDELIMITER ;\n"},
		{"procedure", "DELIMITER ;;\nCREATE DEFINER=`root`@`localhost` PROCEDURE `p`()\nSELECT 1 ;;\nDELIMITER ;\n",
			"DELIMITER ;;\nCREATE PROCEDURE `p`()\nSELECT 1 ;;\nDELIMITER ;\n"},
		{"function", "DELIMITER ;;\nCREATE DEFINER=`root`@`localhost` FUNCTION `f`() RETURNS int\nRETURN 1 ;;\nDELIMITER ;\n",
			"DELIMITER ;;\nCREATE FUNCTION `f`() RETURNS int\nRETURN 1 ;;\nDELIMITER ;\n"},
		{"ansi quotes", "DELIMITER ;;\nCREATE DEFINER=\"root\"@\"localhost\" PROCEDURE \"p\"()\nSELECT 1 ;;\nDELIMITER ;\n",
			"DELIMITER ;;\nCREATE PROCEDURE \"p\"()\nSELECT 1 ;;\nDELIMITER ;\n"},
		{"doubled quotes", "DELIMITER ;;\nCREATE DEFINER=`a``b`@`%` PROCEDURE `p`()\nSELECT 1 ;;\nDELIMITER ;\n",
			"DELIMITER ;;\nCREATE PROCEDURE `p`()\nSELECT 1 ;;\nDELIMITER ;\n"},
		{"two statements in a block",
			"DELIMITER ;;\nCREATE DEFINER=`a`@`b` PROCEDURE `p`()\nBEGIN\nSELECT 1;\nEND ;;\nCREATE DEFINER=`c`@`d` PROCEDURE `q`()\nSELECT 2 ;;\nDELIMITER ;\n",
			"DELIMITER ;;\nCREATE PROCEDURE `p`()\nBEGIN\nSELECT 1;\nEND ;;\nCREATE PROCEDURE `q`()\nSELECT 2 ;;\nDELIMITER ;\n"},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			if got := filtered(t, c.in); got != c.want {
				t.Fatalf("got %q\nwant %q", got, c.want)
			}
			got, err := io.ReadAll(newDefinerFilter(iotest.OneByteReader(strings.NewReader(c.in))))
			if err != nil || string(got) != c.want {
				t.Fatalf("one byte: got %q, %v", got, err)
			}
		})
	}
}

func TestDefinerFilterLeavesOtherText(t *testing.T) {
	forms := []string{
		"/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */",
		"/*!50003 CREATE*/ /*!50017 DEFINER=`a`@`b`*/ /*!50003 TRIGGER `tr` x */;;",
		"/*!50106 CREATE*/ /*!50117 DEFINER=`a`@`b`*/ /*!50106 EVENT `e` x */ ;;",
		"CREATE DEFINER=`a`@`b` PROCEDURE `p`()",
	}
	inputs := map[string]string{
		"goodDump":         goodDump,
		"empty":            "",
		"no final nl":      "SELECT 1;",
		"after DELIM ;":    "DELIMITER ;;\nSELECT 1 ;;\nDELIMITER ;\n" + strings.Join(forms, "\n") + "\n",
		"mid-body DELIM ;": "DELIMITER ;;\nCREATE PROCEDURE `p`()\nBEGIN\nDELIMITER ;\n" + forms[3] + "\nEND ;;\nDELIMITER ;\n",
	}
	for i, f := range forms {
		n := strconv.Itoa(i)
		inputs["insert "+n] = "INSERT INTO `t` VALUES ('" + f + "');\n"
		inputs["comment "+n] = "CREATE TABLE `t` (`a` int COMMENT '" + f + "');\n"
		if i > 0 {
			inputs["outside block "+n] = f + "\n"
		}
		inputs["second line of body "+n] = "DELIMITER ;;\nCREATE PROCEDURE `p`()\n" + f + "\nSELECT 1 ;;\nDELIMITER ;\n"
	}
	inputs["view without algorithm line"] = forms[0] + "\n"
	for name, in := range inputs {
		t.Run(name, func(t *testing.T) {
			if got := filtered(t, in); got != in {
				t.Fatalf("changed:\n got %q\nwant %q", got, in)
			}
			if got, err := io.ReadAll(newDefinerFilter(iotest.OneByteReader(strings.NewReader(in)))); err != nil || string(got) != in {
				t.Fatalf("one byte: changed, %v", err)
			}
		})
	}
}

func TestDefinerFilterLongLines(t *testing.T) {
	big := "INSERT INTO `t` VALUES ('" + strings.Repeat("x", 1<<20) + "');"
	if got := filtered(t, big+"\n"); got != big+"\n" {
		t.Fatal("long INSERT line changed")
	}
	form := "CREATE DEFINER=`a`@`b` PROCEDURE `p`()\n"
	want := "CREATE PROCEDURE `p`()\n"
	// The ";;" ends the line far from, at, and across the 64 KiB buffer edge.
	for _, n := range []int{1 << 20, 64<<10 - 1, 64 << 10, 64<<10 + 1} {
		line := strings.Repeat("x", n-2) + ";;"
		in := "DELIMITER ;;\nSELECT 1 ;;\n" + line + "\n" + form + "DELIMITER ;\n"
		wantOut := "DELIMITER ;;\nSELECT 1 ;;\n" + line + "\n" + want + "DELIMITER ;\n"
		if got := filtered(t, in); got != wantOut {
			t.Fatalf("len %d: form after a long ;; line not changed", n)
		}
		in = "DELIMITER ;;\nSELECT 1 ;;\n" + line[:n-1] + "\n" + form + "DELIMITER ;\n"
		if got := filtered(t, in); got != in {
			t.Fatalf("len %d: form after a long non-;; line changed", n)
		}
	}
}

func TestDefinerFilterPassesReadErrors(t *testing.T) {
	var buf bytes.Buffer
	zw := gzip.NewWriter(&buf)
	zw.Write([]byte(strings.Repeat("INSERT INTO `t` VALUES (1);\n", 5000)))
	zw.Close()
	zr, err := gzip.NewReader(bytes.NewReader(buf.Bytes()[:buf.Len()/2]))
	if err != nil {
		t.Fatal(err)
	}
	_, err = io.ReadAll(newDefinerFilter(zr))
	if !errors.Is(err, io.ErrUnexpectedEOF) {
		t.Fatalf("err = %v, want io.ErrUnexpectedEOF", err)
	}
}
