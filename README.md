[![Latest Stable Version](https://poser.pugx.org/dariusiii/rarinfo/v/stable)](https://packagist.org/packages/dariusiii/rarinfo)
[![Total Downloads](https://poser.pugx.org/dariusiii/rarinfo/downloads)](https://packagist.org/packages/dariusiii/rarinfo)
[![License](https://poser.pugx.org/dariusiii/rarinfo/license)](https://packagist.org/packages/dariusiii/rarinfo)

# RarInfo

Inspect RAR, ZIP, 7z, SRR, PAR2 and SFV files in PHP. Archive metadata and
stored entries can be read directly. Compressed members and encoded 7z headers
require an external client. See the [releases](https://github.com/DariusIII/rarinfo/releases)
for published versions.

## Reading archives

Install with `composer require dariusiii/rarinfo`. The package declares PHP 7.2
through 8.6 support. Enable `iconv` for Unicode filenames in RAR and 7z.

```php
use dariusiii\rarinfo\ArchiveInfo;

require 'vendor/autoload.php';

$archive = new ArchiveInfo();
$archive->setMaxReadBytes(8 * 1024 * 1024);
$archive->setMaxFilenameLength(1024);

if (!$archive->open('example.zip')) {
    throw new RuntimeException($archive->error);
}

foreach ($archive->getArchiveFileList() as $entry) {
    echo $entry['source'].' > '.($entry['name'] ?? $entry['error']).PHP_EOL;
}
```

- `open()` streams a file. `setData($bytes, true)` analyzes a fragment in memory.
  The read limit defaults to 1 MiB and controls signature scans and the amount
  of input retained by `setData()`. It does not cap decompressed output.
- The optional third argument to either method is a zero-based inclusive
  range. For example, `[0, 0]` selects only the first byte.
- Listings show up to 256 bytes per filename by default. Raise the limit before
  opening an archive if truncation could hide extensions. A unique shortened
  name resolves to the complete path for extraction. Ambiguous names fail.
- `getArchiveFileList()` returns a flat list. Pass `true, true` to include
  metadata from embedded SRR, SFV and PAR2 files. Use the returned `source`
  with `getFileData('file.txt', 'main > commented.rar')` or
  `saveFileData('file.txt', $destination, $source)` for raw bytes.
  A compressed entry's range covers packed data. A fragment can contain only
  part of that data, and solid 7z entries can share a packed block.

## External extraction

Configure executable paths before opening the archive, especially for encoded
7z headers. Only the detected format uses its configured client. Encrypted
7z headers remain identifiable without a password. Adjust these paths for your system.

```php
$archive = new ArchiveInfo();
$archive->setExternalClients([
    ArchiveInfo::TYPE_RAR => '/usr/bin/unrar',
    ArchiveInfo::TYPE_ZIP => '/usr/bin/7zz',
    ArchiveInfo::TYPE_SZIP => '/usr/bin/7zz',
]);

if (!$archive->open('example.rar') ||
    $archive->extractFile('entry.txt', 'output.txt', null, 'main > child.zip') === false) {
    throw new RuntimeException($archive->error);
}
```

Choose the destination path in your application. A successful save replaces
the destination with a private file and returns the byte count. External extraction
requires a successful client exit and the expected number of bytes. Without a
destination, `extractFile()` returns the full output in memory. Check for
`=== false` to distinguish errors from empty output. Automatic recursion
does not decrypt password-protected children. Direct `SzipInfo` callers can
set a header password with `setPassword()` before opening the file.

## Reader history

ArchiveReader
-------------------------------
Abstract base class for the various file inspectors that defines the basic API
and implements common methods for file/data handling.

- 3.1 Fixed compatability with Synology NAS
- 3.0 Fixed compatability with OSX
- 2.9 Added clearstatcache() to default reset
- 2.8 Changed getFileList() to return empty array on error
- 2.7 Added strposall() static method
- 2.6 Added methods for creating temporary files
- 2.5 Added support for ArchiveInfo
- 2.4 Fixed getting file sizes on Windows without com_dotnet loaded
- 2.3 Cleaned up code, added convert2hex() method
- 2.2 Added support for Windows timestamps and some tweaks
- 2.1 Code cleanup, made file property protected
- 2.0 Made get/save range methods protected
- 1.9 Improved range checks
- 1.8 Added methods for getting & saving file data by range
- 1.7 Added support for setting analysis byte ranges, improved handling of
      archive file fragments, added default constructor, and misc fixes.
- 1.6 Improved property initialization
- 1.5 Improved method for unpacking unsigned longs
- 1.4 Seeking in files beyond PHP_INT_MAX now throws exception
- 1.3 Improved filesize calculation for large files
- 1.2 Added dos2unixtime() from RarInfo
- 1.1 Added int64() method for handling 64-bit integers
- 1.0 Initial release (derived from RarInfo v2.8, with bugfixes)

ArchiveInfo (extends ArchiveReader)
-----------------------------------
Example class that provides a facade for all the readers in the library, and also
allows recursive inspection of archives packed within archives.

- 2.4 Fixed getReader() return type to support nullable ArchiveReader
- 2.3 Fixed empty() and isset() calls on reader properties
- 2.2 Added option to override extensions filter via setArchiveExtensions()
- 2.1 Added support for SzipInfo (7-zip archives)
- 2.0 Improved error reporting for recursive extraction
- 1.9 Added support for recursive extraction using external clients
- 1.8 Restricted stored archives to supported types only
- 1.7 Added ability to reset the readers list dynamically
- 1.6 Added method for setting the readers list per instance
- 1.5 Restricted next_offset values to main archive files only
- 1.4 Added option for getArchiveFileList() to merge all archive file lists
- 1.3 Improved performance and error reporting
- 1.2 Fixed allowsRecursion() method to return only booleans
- 1.1 Fixed backward-compatibility with PHP < 5.3.0
- 1.0 Initial release

RarInfo (extends ArchiveReader)
-------------------------------
Class for inspecting the contents of RAR archives.

- 5.9 Enhanced RAR 5.0 support with symlink/hardlink and Unix owner parsing
- 5.8 Fixed getFileList() to exclude service blocks (CMT, QO) from file list
- 5.7 Fixes out of memory error with corrupt RAR50 files, issue #9
- 5.6 Improved handling of corrupt RAR 5.0 archives
- 5.5 Fixed conversion of external client file paths
- 5.4 Added 'split_after' field to file listing to assist CRC32 checks
- 5.3 Added CRC32 checksums to the file list output
- 5.2 Changed getFileList() to return empty array on error
- 5.1 Speeded up findFileHeader() method quite a bit
- 5.0 Improved handling of external clients, including Windows fix
- 4.9 Added option for extracting files with external clients
- 4.8 Tweaked File header sanity check
- 4.7 Added support for ArchiveInfo
- 4.6 Fixed handling of archives with encrypted headers
- 4.5 Improved handling of some corrupt sources
- 4.4 Improved analysis performance, cleaned up code, fixed b/c
- 4.3 Added handling of RAR 5.0 Quick Open data
- 4.2 Added basic support for the RAR 5.0 archive format
- 4.1 Added handling of zero-padded RAR files
- 4.0 Tweaked handing of file block headers and summaries
- 3.9 Improved methods for extracting file contents
- 3.8 Added support for byte ranges, better handling of RAR fragments
- 3.7 Added more info to Archive block output
- 3.6 Improved handling of Marker blocks, with new test files
- 3.5 Improved Marker block searching
- 3.4 Improved property initialization
- 3.3 Moved dos2unixtime() to ArchiveReader
- 3.2 Added RarInfo::getFileData() and RarInfo::saveFileData();
      Data & open file handles now persist until closed manually
- 3.1 Now uses ArchiveReader::int64() for handling 64-bit integers
- 3.0 Improved speed when handling RAR file fragments
- 2.9 Refactored quite a lot to allow easier extension
- 2.8 Added support for files larger than PHP_INT_MAX bytes
- 2.7 Fixed read & seek issues
- 2.6 Improved input error checking, fixed reset bug
- 2.5 Code cleanup & optimization, added fileCount
- 2.4 Better method for unpacking unsigned longs
- 2.3 Added skipping of directory entries, unicode fixes
- 2.2 Fixed some seeking issues, added more Archive End info
- 2.1 Better support for analyzing large files from disk via open()
- 2.0 Proper unicode support with ported UnicodeFilename class
- 1.9 Basic unicode support, fixed password & salt info
- 1.8 Better info for multipart files, added PACK_SIZE properly
- 1.7 Improved support for RAR file fragments
- 1.6 Added extra error checking to read method
- 1.5 Improved getSummary method output
- 1.4 Added filename sanity checks & maxFilenameLength variable
- 1.3 Fixed issues with some file headers lacking LONG_BLOCK flag
- 1.2 Tweaked seeking method
- 1.1 Fixed issues with PHP not handling unsigned longs properly (pfft)
- 1.0 Initial release

RarUnicodeFilename (in rarinfo.php)
-----------------------------------
Class for handling unicode filenames in RAR archive listings.

- 1.2 Fixed issues with byte processing
- 1.1 Renamed class to avoid collisions
- 1.0 Initial release

SfvInfo (extends ArchiveReader)
-------------------------------
Class for inspecting the contents of SFV verification files.

- 2.1 Added extra check for correct file length
- 2.0 Changed getFileList() to return empty array on error
- 1.9 Added use_range value to getSummary() output
- 1.8 Added support for ArchiveInfo
- 1.7 Added support for byte ranges
- 1.6 Fixed regex greediness with extra whitespaces
- 1.5 File comments are now stored
- 1.4 Now supports all line ending types
- 1.3 Improved check for valid SFV data only
- 1.2 Fixed last byte being discarded when analyzing
- 1.1 Results of getFileList() made consistent with other inspectors
- 1.0 Initial release

SrrInfo (extends RarInfo)
-------------------------------
Class for inspecting the contents of SRR files and reporting on the RAR files
that they cover, as well as allowing extraction of any stored files that they
might contain.

- 2.3 Changed getFileList() to return empty array on error
- 2.2 Tweak to support RarInfo 4.9
- 2.1 Added stricter check for SRR Marker block
- 2.0 Added support for ArchiveInfo
- 1.9 Improved analysis performance, cleaned up code
- 1.8 Added handling of OSO hash blocks
- 1.7 Improved handling of invalid extraction requests
- 1.6 Added support for byte ranges
- 1.5 Improved handling of Marker blocks
- 1.4 Improved Marker block searching
- 1.3 Improved property initialization
- 1.2 Data & open file handles now persist until closed manually
- 1.1 Added easier reporting of client info
- 1.0 Initial release

Par2Info (extends ArchiveReader)
--------------------------------
Class for inspecting the contents of PAR2 parity files and reporting on the
archives that they cover.

- 1.7 Changed getFileList() to return empty array on error
- 1.6 Added support for ArchiveInfo
- 1.5 Improved analysis performance
- 1.4 Added support for byte ranges
- 1.3 Added block count to file list entries
- 1.2 Improved property initialization
- 1.1 Fixed unpacking of unsigned longs
- 1.0 Initial release

ZipInfo (extends ArchiveReader)
--------------------------------
Class for inspecting the contents of ZIP archives.

- 2.1 Added CRC32 checksums to the file list output
- 2.0 Changed getFileList() to return empty array on error
- 1.9 Improved handling of external clients, including Windows fix
- 1.8 Added option for extracting files with external clients
- 1.7 Fixed finding the marker signature
- 1.6 Added support for ArchiveInfo
- 1.5 Improved analysis performance, cleaned up code
- 1.4 Improved methods for extracting file contents
- 1.3 Added support for byte ranges
- 1.2 Improved property initialization
- 1.1 Fixed filecount when CDR is missing
- 1.0 Initial release

SzipInfo (extends ArchiveReader)
--------------------------------
Class for inspecting the contents of 7-zip (.7z) archives.

- 1.5 Added support for additional compression methods (LZMA2, PPMd, BCJ, ARM, ZSTD, etc.)
- 1.4 Improved processing of substreams info
- 1.3 Fixed getPackedRanges() output
- 1.2 Added CRC32 checksums to the file list output
- 1.1 Fixed parsing of substream digests
- 1.0 Initial release

PipeReader
-------------------------------
A utility class for handling the piped output of an external command.

- 1.2 Added readLine() method
- 1.1 Fixed visibility of pipe handle
- 1.0 Initial release


## Testing

With development dependencies installed, run the following from the project root.

```sh
php tests/fixtures/generate.php
php vendor/bin/phpunit --exclude-group external
RARINFO_UNRAR=/usr/bin/unrar RARINFO_7Z=/usr/bin/7zz php vendor/bin/phpunit
```

The generator writes ignored local snapshots for five data providers. Run it
once before testing. Use `-p` to preview and `-r` to refresh only after reviewing
any parser changes. These snapshots check consistency with the version that
generated them. The explicit test assertions cover expected behavior independently.

The full suite also needs UnRAR and a 7-Zip executable. The environment variables
above override the [local test paths](tests/bin/README.md). CI uses standalone
PHPUnit 8.5 for PHP 7.2 and PHPUnit 9.6 for later PHP versions, keeping the
development lockfile separate from runtime compatibility testing.

The full suite was verified locally on PHP 7.3, 7.4, 8.1, 8.3, 8.4, 8.5 and 8.6.
CI runs the external extraction tests on PHP 8.5 and 8.6.
Nested listing and extraction smoke tests also passed on PHP 7.2, 8.0 and 8.2.
