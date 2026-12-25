"""Upstream preamble parsing, header lines and failure behavior of sep/generate_sep_matrix.py."""

import contextlib
import io
import sys
import tempfile
import unittest
import urllib.error
from pathlib import Path
from unittest import mock

MATRIX_GENERATOR_DIR = Path(__file__).resolve().parents[1]
REPO_ROOT = MATRIX_GENERATOR_DIR.parents[1]
sys.path.insert(0, str(MATRIX_GENERATOR_DIR / "sep"))

import generate_sep_matrix as sep  # noqa: E402
from support import FakeUrlopen  # noqa: E402


def sep_document(*preamble_lines, body=("## Simple Summary", "", "Summary text.")):
    """A SEP document in the upstream layout: title, fenced preamble block, body."""
    return "\n".join(["## Preamble", "", "```", *preamble_lines, "```", "", *body, ""])


def raw_url(number):
    return f"https://raw.githubusercontent.com/stellar/stellar-protocol/master/ecosystem/sep-{number:04d}.md"


SEP_0001 = sep_document("SEP: 0001", "Title: Stellar Info File", "Status: Active", "Version: 2.7.0")
SEP_0005 = sep_document("SEP: 0005", "Title: Key Derivation Methods for Stellar Keys", "Status: Final")
SEP_0010 = sep_document("SEP: 0010", "Title: Stellar Web Authentication", "Status: Active", "Version: 3.4.1")


class ParsePreambleTest(unittest.TestCase):
    def parse(self, document):
        return sep.parse_sep_preamble(document, "sep-test.md")

    def test_version_with_colon(self):
        self.assertEqual(self.parse(SEP_0001), sep.SEPPreamble(status="Active", version="2.7.0"))

    def test_version_without_colon(self):
        document = sep_document("SEP: 0024", "Status: Active", "Version 3.8.0")
        self.assertEqual(self.parse(document), sep.SEPPreamble(status="Active", version="3.8.0"))

    def test_no_version_line(self):
        self.assertEqual(self.parse(SEP_0005), sep.SEPPreamble(status="Final", version=None))

    def test_status_keeps_parenthetical(self):
        status = "Active (Interactive components are deprecated in favor of SEP-24)"
        document = sep_document("SEP: 0006", f"Status: {status}", "Version 4.3.0")
        self.assertEqual(self.parse(document).status, status)

    def test_lines_after_the_preamble_block_are_not_read(self):
        document = sep_document("SEP: 0005", "Status: Final", body=("## Changelog", "", "Version 9.9.9"))
        self.assertEqual(self.parse(document), sep.SEPPreamble(status="Final", version=None))

    def test_missing_preamble_heading_reads_the_first_40_lines(self):
        document = "\n".join(["# SEP-0099", "", "Status: Draft", "Version: 0.1.0", "", "Text."])
        self.assertEqual(self.parse(document), sep.SEPPreamble(status="Draft", version="0.1.0"))

    def test_fallback_stops_after_40_lines(self):
        document = "\n".join(["# SEP-0099"] + ["Text."] * 39 + ["Status: Draft"])
        with self.assertRaisesRegex(ValueError, "no Status line"):
            self.parse(document)

    def test_missing_status_raises(self):
        with self.assertRaisesRegex(ValueError, "sep-test.md: no Status line"):
            self.parse(sep_document("SEP: 0001", "Version: 2.7.0"))

    def test_unrecognized_version_line_raises(self):
        with self.assertRaisesRegex(ValueError, "unrecognized Version line 'Version: 1.0.0 draft'"):
            self.parse(sep_document("Status: Draft", "Version: 1.0.0 draft"))


class FetchTest(unittest.TestCase):
    def test_request_error_names_the_url(self):
        routes = {raw_url(2): urllib.error.URLError("connection reset")}
        with mock.patch("urllib.request.urlopen", FakeUrlopen(routes)):
            with self.assertRaisesRegex(RuntimeError, r"GET .*/sep-0002\.md failed: .*connection reset"):
                sep.fetch_sep_document(2)


class HeaderLinesTest(unittest.TestCase):
    def render_header(self, version):
        matrix = sep.CompatibilityMatrix(
            sep_info=sep.SEPInfo(
                number=1,
                title="Stellar Info File",
                url="https://github.com/stellar/stellar-protocol/blob/master/ecosystem/sep-0001.md",
                status="Active",
                version=version,
            ),
            overall_status=sep.SupportStatus.SUPPORTED,
            sdk_version="1.15.0",
            generated_at="2026-09-29 10:00 UTC",
        )
        return sep.MatrixRenderer().render_matrix(matrix).split("\n")[:8]

    def test_sep_version_and_status_follow_the_support_status(self):
        self.assertEqual(self.render_header("2.7.0"), [
            "# SEP-01: Stellar Info File",
            "",
            "**Status:** ✅ Supported  ",
            "**SEP Version:** 2.7.0  ",
            "**SEP Status:** Active  ",
            "**SDK Version:** 1.15.0  ",
            "**Generated:** 2026-09-29 10:00 UTC  ",
            "**Spec:** [https://github.com/stellar/stellar-protocol/blob/master/ecosystem/sep-0001.md]"
            "(https://github.com/stellar/stellar-protocol/blob/master/ecosystem/sep-0001.md)",
        ])

    def test_missing_version_prints_na(self):
        self.assertEqual(self.render_header(None)[3], "**SEP Version:** N/A  ")


class TransferFieldsTest(unittest.TestCase):
    def sections(self, analyzer):
        document = sep.SEPDocument(analyzer.sep_url, "", sep.SEPPreamble(status="Active", version=None))
        matrix = analyzer(sep.SDKAnalyzer(REPO_ROOT), document).analyze()
        return matrix.sections

    def test_sep6_funding_methods(self):
        sections = self.sections(sep.SEP06Analyzer)
        fields = [field for section in sections for field in section.fields]
        for name, suffix, prop in [('funding_method', 'Request', 'fundingMethod'),
                                   ('funding_methods', 'Asset', 'fundingMethods')]:
            self.assertCountEqual(
                [field.sdk_class for field in fields if field.name == name],
                [f'Required. {kind}{suffix}.${prop}' for kind in
                 ('Deposit', 'DepositExchange', 'Withdraw', 'WithdrawExchange')],
            )
        withdrawal = next(field for field in fields if field.sdk_class.endswith('WithdrawRequest.$type'))
        self.assertEqual(withdrawal.sdk_class, 'WithdrawRequest.$type')
        self.assertIn('deprecated', withdrawal.notes)
        self.assertIn('funding_method', withdrawal.notes)
        names = [section.name for section in sections]
        response = names.index('Withdraw Response Fields')
        for offset, operation in enumerate(('Deposit', 'Withdraw'), start=1):
            section = sections[response + offset]
            self.assertEqual(section.name, f'{operation} Exchange Request Parameters')
            self.assertIn(f'GET /{operation.lower()}-exchange', section.description)
            self.assertEqual([field.name for field in section.fields], ['funding_method'])

    def test_sep24_fee_details(self):
        rows = {(field.name, field.sdk_class) for section in self.sections(sep.SEP24Analyzer)
                for field in section.fields}
        for name, member in [
            ('fee_details', 'Required. SEP24Transaction.$feeDetails'),
            ('total', 'Required. SEP24FeeDetails.$total'),
            ('asset', 'Required. SEP24FeeDetails.$asset'),
            ('breakdown', 'SEP24FeeDetails.$breakdown'),
            ('name', 'Required. SEP24FeeDetailsBreakdown.$name'),
            ('amount', 'Required. SEP24FeeDetailsBreakdown.$amount'),
            ('description', 'SEP24FeeDetailsBreakdown.$description'),
        ]:
            self.assertIn((name, member), rows)


class GeneratorRunTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.output = Path(tmp.name)

    def run_main(self, routes, *sep_numbers, sdk_root=REPO_ROOT):
        fake = FakeUrlopen(routes)
        argv = ["generate_sep_matrix.py", "--sdk-root", str(sdk_root), "--output", str(self.output),
                "--sep", *(str(number) for number in sep_numbers)]
        with mock.patch.object(sys, "argv", argv), \
                mock.patch("urllib.request.urlopen", fake), \
                contextlib.redirect_stderr(io.StringIO()):
            try:
                sep.main()
            except SystemExit as exit_:
                return exit_.code, fake
        return 0, fake

    def test_writes_preamble_values_fetched_by_sep_number(self):
        exit_code, fake = self.run_main({raw_url(5): SEP_0005}, 5)

        self.assertEqual(exit_code, 0)
        self.assertEqual(fake.urls, [raw_url(5)])
        lines = (self.output / "SEP-0005_COMPATIBILITY_MATRIX.md").read_text(encoding="utf-8").split("\n")
        self.assertEqual(lines[3:5], ["**SEP Version:** N/A  ", "**SEP Status:** Final  "])

    def test_one_failing_fetch_writes_no_file_and_exits_nonzero(self):
        routes = {
            raw_url(1): SEP_0001,
            raw_url(2): urllib.error.URLError("connection reset"),
            raw_url(10): SEP_0010,
        }
        with mock.patch.object(sep.SEPMatrixGenerator, "write_outputs") as write_outputs, \
                mock.patch.object(sep.SEP01Analyzer, "analyze", autospec=True) as analyze_sep_01:
            exit_code, _ = self.run_main(routes, 1, 2, 10)

        self.assertNotEqual(exit_code, 0)
        write_outputs.assert_not_called()
        analyze_sep_01.assert_not_called()
        self.assertEqual(list(self.output.iterdir()), [])

    def test_malformed_preamble_writes_no_file(self):
        routes = {raw_url(1): SEP_0001, raw_url(10): sep_document("SEP: 0010", "Version: 3.4.1")}

        exit_code, _ = self.run_main(routes, 1, 10)

        self.assertNotEqual(exit_code, 0)
        self.assertEqual(list(self.output.iterdir()), [])

    def test_failing_analyzer_writes_no_file(self):
        routes = {raw_url(1): SEP_0001, raw_url(5): SEP_0005}
        with mock.patch.object(sep.SEP05Analyzer, "analyze", side_effect=RuntimeError("analyzer defect")):
            exit_code, _ = self.run_main(routes, 1, 5)

        self.assertNotEqual(exit_code, 0)
        self.assertEqual(list(self.output.iterdir()), [])

    def test_unreadable_sdk_version_writes_no_file(self):
        with tempfile.TemporaryDirectory() as sdk_root:
            exit_code, _ = self.run_main({raw_url(1): SEP_0001}, 1, sdk_root=sdk_root)

        self.assertNotEqual(exit_code, 0)
        self.assertEqual(list(self.output.iterdir()), [])


class SEP51EvidenceTest(unittest.TestCase):
    def test_pattern_matching_no_line_raises_naming_file_and_pattern(self):
        with tempfile.TemporaryDirectory() as tmp:
            helper = Path(tmp) / sep.SEP51Analyzer._HELPER_PATH
            helper.parent.mkdir(parents=True)
            helper.write_text("<?php\nclass XdrJsonHelper\n{\n    public static function bytesToHex() {}\n}\n",
                              encoding="utf-8")
            analyzer = sep.SEP51Analyzer(sep.SDKAnalyzer(Path(tmp)), document=None)

            self.assertEqual(
                analyzer._cite_first(sep.SEP51Analyzer._HELPER_PATH, r"public static function bytesToHex"),
                "`Soneso/StellarSDK/Xdr/XdrJsonHelper.php:4`",
            )
            with self.assertRaisesRegex(
                RuntimeError,
                r"'public static function hexToBytes' matches no line of Soneso/StellarSDK/Xdr/XdrJsonHelper\.php",
            ):
                analyzer._cite_first(sep.SEP51Analyzer._HELPER_PATH, r"public static function hexToBytes")


class SEP51MuxedContractEvidenceTest(unittest.TestCase):
    MUXED_CONTRACT = "Soneso/StellarSDK/Xdr/XdrMuxedContract.php"
    SC_ADDRESS = "Soneso/StellarSDK/Xdr/XdrSCAddressBase.php"
    W_EVIDENCE = {
        MUXED_CONTRACT: (
            "return StrKey::encodeMuxedContractId($packed);",
            "$raw = StrKey::decodeMuxedContractId($value);",
        ),
        SC_ADDRESS: (
            "return $this->muxedContract->toJsonValue();",
            "if ($prefix === 'W') {",
            "$result->muxedContract = XdrMuxedContract::fromJsonValue($value);",
        ),
    }

    def sources(self):
        sources = {
            self.MUXED_CONTRACT: "\n".join(self.W_EVIDENCE[self.MUXED_CONTRACT]),
            self.SC_ADDRESS: "public function toJsonValue() {}\n"
                             + "\n".join(self.W_EVIDENCE[self.SC_ADDRESS]),
            sep.SEP51Analyzer._STRKEY_PATH: "\n".join(
                f"public static function {name}() {{}}" for name in (
                    "encodeAccountId", "encodeContractIdHex", "encodeMuxedAccountId",
                    "encodeClaimableBalanceIdHex", "encodeLiquidityPoolIdHex",
                    "encodePreAuthTx", "encodeSha256Hash", "encodeXdrSignedPayload",
                )
            ),
            sep.SEP51Analyzer._HELPER_PATH: "\n".join(
                f"public static function {name}() {{}}" for name in (
                    "int128PartsToString", "stringToInt128Parts",
                    "uint128PartsToString", "stringToUint128Parts",
                    "int256PartsToString", "stringToInt256Parts",
                    "uint256PartsToString", "stringToUint256Parts",
                )
            ),
        }
        for name in ("MuxedAccountMed25519", "ClaimableBalanceID", "SignerKeyType",
                     "AssetAlphaNum4", "AssetAlphaNum12", "AllowTrustOperationAsset"):
            sources[f"Soneso/StellarSDK/Xdr/Xdr{name}Base.php"] = "public function toJsonValue() {}\n"
        return sources

    def stellar_types(self, sources):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for name, source in sources.items():
                path = root / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text("<?php\n" + source + "\n", encoding="utf-8")
            analyzer = sep.SEP51Analyzer(sep.SDKAnalyzer(root), document=None)
            return analyzer._section_b_stellar_types()

    def test_muxed_contract_row_follows_pool_id_and_cites_both_types(self):
        fields = self.stellar_types(self.sources()).fields
        names = [field.name for field in fields]
        self.assertIn("MuxedContract (W-strkey)", names)
        index = names.index("MuxedContract (W-strkey)")
        self.assertEqual(names[index - 1:index + 2], [
            "PoolID (L-strkey)", "MuxedContract (W-strkey)", "SignerKey (G/T/X/P strkey)",
        ])
        self.assertEqual(fields[index].status, sep.SupportStatus.SUPPORTED)
        for citation in (f"{self.MUXED_CONTRACT}:2", f"{self.MUXED_CONTRACT}:3",
                         f"{self.SC_ADDRESS}:3", f"{self.SC_ADDRESS}:4", f"{self.SC_ADDRESS}:5"):
            self.assertIn(f"`{citation}`", fields[index].notes)

    def test_missing_w_conversion_evidence_raises(self):
        for name, snippets in self.W_EVIDENCE.items():
            for snippet in snippets:
                with self.subTest(file=name, missing=snippet):
                    sources = self.sources()
                    sources[name] = sources[name].replace(snippet, "")
                    with self.assertRaises(RuntimeError) as raised:
                        self.stellar_types(sources)
                    self.assertIn(f"matches no line of {name}", str(raised.exception))

    def test_absent_muxed_contract_source_raises(self):
        sources = self.sources()
        sources.pop(self.MUXED_CONTRACT)
        with self.assertRaises(RuntimeError) as raised:
            self.stellar_types(sources)
        self.assertIn(f"evidence file {self.MUXED_CONTRACT} cannot be read", str(raised.exception))


if __name__ == "__main__":
    unittest.main()
