<?php
namespace dariusiii\rarinfo;

use COM;

/**
 * Abstract base class for all archive file inspectors.
 *
 * @author     Hecks
 * @copyright  (c) 2010-2013 Hecks
 * @license    Modified BSD
 * @version    3.2
 */
abstract class ArchiveReader
{
	// ------ Class variables and methods -----------------------------------------
    public  $externalClient;
	private $name;
	
	/**
	 * Unpacks data from a binary string.
	 *
	 * This method helps in particular to fix unpacking of unsigned longs on 32-bit
	 * systems due to PHP internal quirks.
	 *
	 * @param   string   $format    format codes for unpacking
	 * @param   string   $data      the packed string
	 * @param   boolean  $fixLongs  should unsigned longs be fixed?
	 * @return  array    the unpacked data
	 */
	public static function unpack($format, $data, $fixLongs = true): array
	{
		$unpacked = unpack($format, $data);
		$longs = 'VNL';

		// Fix conversion of unsigned longs on 32-bit systems
		if ($fixLongs && PHP_INT_SIZE <= 4 && preg_match("/[{$longs}]++/", $format)) {
			$codes = explode('/', $format);
			foreach ($unpacked as $key => $value) {
				$code = array_shift($codes);
				if ($value < 0 && strpos($longs, $code[0]) !== false) {
					$unpacked[$key] = $value + 0x100000000; // converts to float
				}
			}
		}

		return $unpacked;
	}

	/**
	 * Converts two longs to a float to represent a 64-bit integer on 32-bit
	 * systems, otherwise returns the integer.
	 *
	 * If more precision is needed, the bcmath functions should be used.
	 *
	 * @param   integer  $low   the low 32 bits
	 * @param   integer  $high  the high 32 bits
	 * @return  float|integer
	 */
	public static function int64($low, $high)
	{
		return ($low + ($high * 0x100000000));
	}

	/**
	 * Converts DOS standard timestamps to UNIX timestamps.
	 *
	 * @param   integer  $dostime  DOS timestamp
	 * @return  integer  UNIX timestamp
	 */
	public static function dos2unixtime($dostime): int
	{
		$sec  = 2 * ($dostime & 0x1f);
		$min  = ($dostime >> 5) & 0x3f;
		$hrs  = ($dostime >> 11) & 0x1f;
		$day  = ($dostime >> 16) & 0x1f;
		$mon  = ($dostime >> 21) & 0x0f;
		$year = (($dostime >> 25) & 0x7f) + 1980;

		return mktime($hrs, $min, $sec, $mon, $day, $year);
	}

	/**
	 * Converts Windows FILETIME format timestamps to UNIX timestamps.
	 *
	 * @param   integer  $low   the low 32 bits
	 * @param   integer  $high  the high 32 bits
	 * @return  integer  UNIX timestamp
	 */
	public static function win2unixtime($low, $high): int
	{
		$ushift = 116444736000000000;
		$ftime  = self::int64($low, $high);

		return (int) floor(($ftime - $ushift) / 10000000);
	}

	/**
	 * Formats integer archive fields, including unsigned 64-bit decimal strings.
	 *
	 * @param   mixed  $value  the numeric value to convert
	 * @return  void
	 */
	public static function convert2hex(&$value): void
	{
		if (is_int($value) && $value >= 0) {
			$value = dechex($value);
			return;
		}
		if (!is_numeric($value)) {
			return;
		}

		$decimal = is_float($value) && floor($value) === $value ? sprintf('%.0F', $value) : (string) $value;
		if (!preg_match('/^[+-]?0*([0-9]{1,20})$/D', $decimal, $matches)) {
			return;
		}
		$digits = $matches[1];
		if ((string) (int) $digits === $digits) {
			$value = dechex((int) $digits);
			return;
		}

		// base_convert() loses precision above PHP_INT_MAX and emits a notice on PHP 8.6.
		$hex = '';
		while ($digits !== '') {
			$quotient = '';
			$remainder = 0;
			for ($i = 0, $length = strlen($digits); $i < $length; $i++) {
				$number = $remainder * 10 + (int) $digits[$i];
				if ($quotient !== '' || $number >= 16) {
					$quotient .= intdiv($number, 16);
				}
				$remainder = $number % 16;
			}
			$hex = dechex($remainder).$hex;
			$digits = $quotient;
		}
		$value = $hex;
	}

	/**
	 * Calculates the size of the given file.
	 *
	 * This is fiddly on 32-bit systems for sizes larger than 2GB due to internal
	 * limitations - filesize() returns a signed long - and so needs hackery.
	 *
	 * @param   string   $file  full path to the file
	 * @return  integer|float|false   the file size in bytes or false on failure
	 */
	public static function getFileSize($file)
	{
		if (strpos($file, "\0") !== false) {
			return false;
		}

		// 64-bit systems should be OK
		if (PHP_INT_SIZE > 4) {
			return filesize($file);
		}

		// Hack for Windows
		if (DIRECTORY_SEPARATOR === '\\') {
			if (! extension_loaded('com_dotnet')) {
				return trim(shell_exec('for %f in ('.escapeshellarg($file).') do @echo %~zf')) + 0;
			}
			$f = (new COM('Scripting.FileSystemObject'))->GetFile($file);
			return $f->Size + 0;
		}

		// Hack for *nix
		$os = PHP_OS;
		if (stripos($os, 'Darwin') !== false) {
			$command = 'stat -f %z '.escapeshellarg($file);
		} elseif (stripos($os, 'DiskStation') !== false) {
			$command = 'ls -l '.escapeshellarg($file).' | awk \'{print $5}\'';
		} else {
			$command = 'stat -c %s '.escapeshellarg($file);
		}
		return trim(shell_exec($command)) + 0;
	}

	/**
	 * Returns human-readable byte sizes as formatted strings.
	 *
	 * @param   integer  $bytes  the size to format
	 * @param   integer  $round  decimal places limit
	 * @return  string   human-readable size
	 */
	public static function formatSize($bytes, $round=1): string
	{
		$suffix = ['B', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];
		for ($i = 0; $bytes > 1024 && isset($suffix[$i+1]); $i++) {
			$bytes /= 1024;
		}
		return round($bytes, $round).' '.$suffix[$i];
	}

	/**
	 * Creates a directory if it doesn't already exist.
	 *
	 * @param   string $dir the directory path
	 *
	 * @return  boolean  false if the directory already exists
	 * @throws \RuntimeException
	 */
	public static function makeDirectory($dir): bool
	{
		if (strpos($dir, "\0") !== false || file_exists($dir)) {
			return false;
		}

		if (!mkdir($dir, 0777, true) && !is_dir($dir)) {
			throw new \RuntimeException(sprintf('Directory "%s" was not created', $dir));
		}

		return true;
	}

	/**
	 * Returns all the positions of a case-sensitive needle in a haystack string.
	 * With an array of needles, the result will be a sorted list with the positions
	 * as keys and a list of all matching needle keys as the values.
	 *
	 * @param   string       $haystack the string to search
	 * @param   string|array $needle   the string or list of strings to find
	 * @param int            $offset
	 *
	 * @return  array|boolean  the needle positions, or false if none found
	 */
	public static function strposall($haystack, $needle, $offset = 0)
	{
		$start   = $offset;
		$hlen    = strlen($haystack);
		$isArray = is_array($needle);
		$results = [];

		foreach ((array) $needle as $key => $value) {
			if (($vlen = strlen($value)) === 0) {
				continue;
			}
			while ($offset < $hlen && ($pos = strpos($haystack, $value, $offset)) !== false) {
				$offset = $pos + $vlen;
				if ($isArray) {
					$results[$pos][] = $key;
				} else {
					$results[$pos] = $pos;
				}
			}
			$offset = $start;
		}
		if (!empty($results)) {
			ksort($results);
			return $isArray ? $results : array_values($results);
		}

		return false;
	}

	// ------ Instance variables and methods ---------------------------------------

	/**
	 * The last error message.
	 * @var string
	 */
	public $error = '';

	/**
	 * The number of files in the archive file/data.
	 * @var integer
	 */
	public $fileCount = 0;

	/**
	 * Default constructor for loading and analyzing archive files.
	 *
	 * @param   string  $file       path to the archive file
	 * @param   boolean $isFragment true if file is an archive fragment
	 * @param   array   $range      the start and end byte positions
	 *
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function __construct(?string $file = null, bool $isFragment = false, ?array $range = null)
	{
		if ($file) {
			$this->open($file, $isFragment, $range);
		}
	}

	/**
	 * Opens a handle to the archive file and analyzes the archive contents,
	 * optionally within a defined byte range only.
	 *
	 * @param   string  $file       path to the file
	 * @param   boolean $isFragment true if file is an archive fragment
	 * @param   array   $range      the start and end byte positions
	 *
	 * @return  boolean  false if archive analysis fails
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function open(string $file, bool $isFragment = false, ?array $range = null): bool
	{
		$this->reset();
		$this->isFragment = $isFragment;
		if (!$this->setRange($range)) {
			return false;
		}

		if (strpos($file, "\0") !== false) {
			$this->error = 'Invalid archive path';
			return false;
		}
		if (!$file || !($archive = realpath($file)) || !is_file($archive)) {
			$this->error = "File does not exist ($file)";
			return false;
		}

		$this->file = $archive;
		$this->fileSize = self::getFileSize($archive);
		if (!$this->fileSize) {
			$this->error = 'Empty or unreadable archive file';
			return false;
		}
		if (!isset($range[1])) {
			$this->end = $this->fileSize - 1;
		}
		if (!$this->checkRange()) {
			return false;
		}

		// Open the file handle
		$this->handle = @fopen($archive, 'rb');
		if (!$this->handle) {
			$this->handle = null;
			$this->error = "Could not open archive ($archive)";
			return false;
		}
		$this->rewind();

		return $this->analyze();
	}

	/**
	 * Loads data up to maxReadBytes and analyzes the archive contents, optionally
	 * within a defined byte range only.
	 *
	 * This method is recommended when dealing with file fragments.
	 *
	 * @param   string  $data       archive data to be analyzed
	 * @param   boolean $isFragment true if data is an archive fragment
	 * @param   array   $range      the start and end byte positions
	 *
	 * @return  boolean  false if archive analysis fails
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function setData(string $data, bool $isFragment = false, ?array $range = null): bool
	{
		$this->reset();
		$this->isFragment = $isFragment;
		if (!$this->setRange($range)) {
			return false;
		}

		if (($dsize = strlen($data)) === 0) {
			$this->error = 'No data was passed, nothing to analyze';
			return false;
		}

		// Store the data locally up to max bytes
		$data = ($dsize > $this->maxReadBytes) ? substr($data, 0, $this->maxReadBytes) : $data;
		$this->dataSize = strlen($data);
		if (!isset($range[1])) {
			$this->end = $this->dataSize - 1;
		}
		if (!$this->checkRange()) {
			return false;
		}
		$this->data = $data;

		$this->rewind();
		return $this->analyze();
	}

	/**
	 * Closes any open file handle and unsets any stored data.
	 *
	 * @return  void
	 */
	public function close(): void
	{
		if (is_resource($this->handle)) {
			fclose($this->handle);
			$this->handle = null;
		}
		$this->data = '';
	}

	/**
	 * Sets the maximum number of stored data bytes to analyze.
	 *
	 * @param   integer  $bytes  the max bytes to read
	 * @return  void
	 */
	public function setMaxReadBytes($bytes): void
	{
		if (is_int($bytes) && $bytes > 0) {
			$this->maxReadBytes = $bytes;
		}
	}

	/**
	 * Sets the maximum filename length in bytes, including any directory path.
	 *
	 * @param   integer  $bytes  the max filename bytes to retain
	 * @return  void
	 */
	public function setMaxFilenameLength($bytes): void
	{
		if (is_int($bytes) && $bytes > 0) {
			$this->maxFilenameLength = $bytes;
		}
	}

	/**
	 * A full summary will be returned by default when converting the archive
	 * object to a string, such as when echoing it.
	 *
	 * @return  string  archive summary
	 */
	public function __toString()
	{
		return (string) print_r($this->getSummary(true), true);
	}

	/**
	 * Magic method for accessing protected properties.
	 *
	 * @param   string  $name  the property name
	 * @return  mixed   the property value
	 * @throws  \RuntimeException
	 * @throws  \LogicException
	 */
	public function __get($name)
	{
		// For backwards compatibility
		if ($name === 'file') {
			return $this->file;
		}

		if (!isset($this->$name)) {
			throw new \RuntimeException('Undefined property: ' . get_class($this) . '::$' . $name);
		}

		throw new \LogicException('Cannot access protected property '.get_class($this).'::$'.$name);
	}

	/**
	 * @param $name
	 *
	 * @return bool
	 */
	public function __isset($name)
	{
		return isset($this->$name);
	}

    /**
     * @param $name
     * @param $value
     */
	public function __set($name, $value)
    {
        $this->$name = $value;
    }

    /**
	 * Class destructor.
	 *
	 * @return  void
	 */
	public function __destruct()
	{
		$this->deleteTempFiles();
	}

	/**
	 * Convenience method that outputs a summary list of the archive information,
	 * useful for pretty-printing.
	 *
	 * @param   boolean  $full  return a full summary?
	 * @return  array    archive summary
	 */
	abstract public function getSummary($full = false): array;

	/**
	 * Parses the stored archive info and returns a list of records for each of the
	 * files in the archive.
	 *
	 * @return  array  list of file records, empty if none are available
	 */
	abstract public function getFileList(): array;

	/**
	 * Returns the position of the archive marker/signature.
	 *
	 * @return  mixed  Marker position, or false if none found
	 */
	abstract public function findMarker();

	/**
	 * Parses the archive data and stores the results locally.
	 *
	 * @return  boolean  false if parsing fails
	 */
	abstract protected function analyze(): bool;

	/**
	 * Path to the archive file (if any).
	 * @var string
	 */
	protected $file = '';

	/**
	 * File handle for the current archive.
	 * @var resource
	 */
	protected $handle;

	/**
	 * The maximum number of stored data bytes to analyze.
	 * @var integer
	 */
	protected $maxReadBytes = 1048576;

	/**
	 * The maximum length of filenames (for sanity checking).
	 * @var integer
	 */
	protected $maxFilenameLength = 256;

	/**
	 * Is this a file/data fragment?
	 * @var boolean
	 */
	protected $isFragment = false;

	/**
	 * The stored archive file data.
	 * @var string
	 */
	protected $data = '';

	/**
	 * The size in bytes of the currently stored data.
	 * @var integer
	 */
	protected $dataSize = 0;

	/**
	 * The size in bytes of the archive file.
	 * @var integer
	 */
	protected $fileSize = 0;

	/**
	 * The starting position for the analysis.
	 * @var integer
	 */
	protected $start = 0;

	/**
	 * The ending position for the analysis.
	 * @var integer
	 */
	protected $end = 0;

	/**
	 * The number of bytes to analyze from the $start position.
	 * @var integer
	 */
	protected $length = 0;

	/**
	 * The current position relative to the $start position.
	 * @var integer
	 */
	protected $offset = 0;

	/**
	 * The position of the marker/signature relative to the $start position.
	 * @var integer
	 */
	protected $markerPosition;

	/**
	 * The list of any temporary files created by the reader.
	 * @var array
	 */
	protected $tempFiles = [];

	/**
	 * Sets the absolute start and end positions in the file/data to be analyzed
	 * (zero-indexed and inclusive of the end byte).
	 *
	 * @param   array    $range  the start and end byte positions
	 * @return  boolean  false if ranges are invalid
	 */
	protected function setRange(?array $range = null): bool
	{
		foreach ([$range[0] ?? 0, $range[1] ?? 0] as $value) {
			if ((!is_int($value) && !(is_string($value) && preg_match('/^[0-9]+$/D', $value)))
				|| $value < 0 || $value > PHP_INT_MAX) {
				$this->error = 'Start and end points must be positive integers or zero';
				return false;
			}
		}
		$start = (int) ($range[0] ?? 0);
		$end = (int) ($range[1] ?? 0);
		if ($end < $start) {
			$this->error = "End point ($end) must be higher than start point ($start)";
			return false;
		}
		$this->start = $start;
		$this->end = $end;

		return $this->checkRange();
	}

	/**
	 * Determines whether the currently set start and end ranges are within the
	 * bounds of the available data, and if not sets an error message.
	 *
	 * @return  boolean
	 */
	protected function checkRange(): bool
	{
		$this->length = $this->end - $this->start + 1;
		$mlen = $this->file ? $this->fileSize : $this->dataSize;
		if ($mlen && ($this->end >= $mlen || $this->start >= $mlen || $this->length < 1)) {
			$this->error = "Byte range ({$this->start}-{$this->end}) is invalid";
			return false;
		}
		$this->error = '';

		return true;
	}

	/**
	 * Returns data within the given absolute byte range of the current file/data.
	 *
	 * @param   array $range the absolute start and end positions
	 *
	 * @return  string|boolean  the requested data or false on error
	 * @throws \InvalidArgumentException
	 * @throws \RangeException
	 * @throws \RuntimeException
	 */
	protected function getRange(array $range)
	{
		return $this->withRange($range, function () {
			return $this->read($this->length);
		});
	}

	private function withRange(array $range, callable $operation)
	{
		$original = [$this->start, $this->end, $this->length, $this->offset];
		try {
			if (!$this->setRange($range)) {
				return false;
			}
			$this->seek(0);
			return $operation();
		} finally {
			[$this->start, $this->end, $this->length, $offset] = $original;
			$this->seek($offset);
		}
	}

	/**
	 * Saves data within the given absolute byte range of the current file/data to
	 * the destination file.
	 *
	 * @param   array  $range       the absolute start and end positions
	 * @param   string $destination full path of the file to create
	 *
	 * @return  integer|boolean  number of bytes written or false on error
	 * @throws \InvalidArgumentException
	 * @throws \RangeException
	 * @throws \RuntimeException
	 */
	protected function saveRange(array $range, $destination)
	{
		return $this->withRange($range, function () use ($destination) {
			return $this->writeDestination($destination, function () {
				return $this->read(min(65536, $this->length - $this->offset));
			});
		});
	}

	/** Resolve one exact name or a unique display name without passing a truncated path to a client. */
	protected function getFileInfo($filename)
	{
		$limit = $this->maxFilenameLength;
		try {
			$this->maxFilenameLength = PHP_INT_MAX;
			$files = $this->getFileList(true);
		} finally {
			$this->maxFilenameLength = $limit;
		}

		$match = false;
		foreach ($files as $file) {
			if (!isset($file['name']) || ($file['name'] !== $filename && substr($file['name'], 0, $limit) !== $filename)) {
				continue;
			}
			if ($match !== false) {
				return false;
			}
			$match = $file;
		}
		return $match;
	}

	/** Read a raw file entry, including a stored file with no payload. */
	protected function readFileEntry($filename, $destination = null)
	{
		if ($this->data === '' && !is_resource($this->handle)) {
			$this->error = 'No archive data available';
			return false;
		}
		$info = $this->getFileInfo($filename);
		$this->error = '';
		if (isset($info['range'])) {
			$range = explode('-', $info['range']);
			return $destination === null ? $this->getRange($range) : $this->saveRange($range, $destination);
		}
		if ($info && $info['size'] === 0 && empty($info['compressed']) && empty($info['pass'])) {
			return $destination === null ? '' : $this->writeDestination($destination, function () {
				return '';
			});
		}
		$this->error = "Could not find file info for: ({$filename})";
		return false;
	}

	/** Publish the destination only after the producer and all writes succeed. */
	private function writeDestination($destination, callable $nextChunk)
	{
		if (strpos($destination, "\0") !== false) {
			$this->error = 'Invalid destination path';
			return false;
		}
		$dir = realpath(dirname($destination));
		if (!$dir || !is_dir($dir) || (file_exists($destination) && (!is_file($destination) || !is_writable($destination)))
			|| ($this->file && realpath($destination) === $this->file)) {
			$this->error = "Invalid destination ($destination)";
			return false;
		}
		$temp = @tempnam($dir, 'rar');
		if ($temp === false) {
			$this->error = "Could not create destination ($destination)";
			return false;
		}
		$handle = null;
		try {
			if (dirname($temp) !== $dir || !($handle = @fopen($temp, 'wb'))) {
				$this->error = "Could not open destination ($destination)";
				return false;
			}
			$written = 0;
			while (($chunk = $nextChunk()) !== '') {
				if ($chunk === false) {
					return false;
				}
				while ($chunk !== '') {
					$count = @fwrite($handle, $chunk);
					if (!$count) {
						$this->error = "Could not write destination ($destination)";
						return false;
					}
					$written += $count;
					$chunk = substr($chunk, $count);
				}
			}
			if (!@fflush($handle) || !@fclose($handle) || !@rename($temp, $destination)) {
				$this->error = "Could not finish destination ($destination)";
				return false;
			}
			$temp = null;
			return $written;
		} finally {
			if (is_resource($handle)) {
				fclose($handle);
			}
			if ($temp !== null) {
				@unlink($temp);
			}
		}
	}

	/** Stream one member and check the client status before committing output. */
	protected function extractWithClient($filename, $destination, $password, string $options, bool $unrar)
	{
		if (!$this->externalClient || (!$this->file && $this->data === '')) {
			$this->error = 'An external client and valid data source are needed';
			return false;
		}
		if (!($info = $this->getFileInfo($filename))) {
			$this->error = "Could not find file info for: ({$filename})";
			return false;
		}
		$filename = $info['name'];
		if (strpos($filename, "\0") !== false || ($unrar && strpbrk($filename, '*?') !== false)) {
			$this->error = 'Cannot extract this member by its literal name';
			return false;
		}
		if ($password === null && !empty($info['pass'])) {
			$this->error = "The file is passworded: ({$filename})";
			return false;
		}
		$this->error = '';
		// External clients need a standalone archive for a stored child range.
		if ($this->start !== 0 || $this->length !== ($this->file ? $this->fileSize : $this->dataSize)) {
			if ($this->tempDataFile === null) {
				$temp = $this->createTempFile();
				if ($this->saveRange([$this->start, $this->end], $temp) === false) {
					return false;
				}
				$this->tempDataFile = $temp;
			}
			$source = $this->tempDataFile;
		} else {
			$source = $this->file ?: $this->createTempDataFile();
		}
		if ($unrar && DIRECTORY_SEPARATOR !== '\\') {
			$filename = str_replace('\\', '/', $filename);
		}
		$pass = $password !== null && $password !== '' ? '-p'.escapeshellarg($password) : ($unrar ? '-p-' : '');
		$errorFile = $this->createTempFile();
		$command = escapeshellarg($this->externalClient)." $options $pass -- "
			.escapeshellarg($source).' '.escapeshellarg($this->sanitizeString($filename))
			.' 2> '.escapeshellarg($errorFile);
		$pipe = new PipeReader;
		try {
			if (!$pipe->open($command)) {
				$this->error = 'Could not start external client';
				return false;
			}
			$remaining = $info['size'];
			$nextChunk = function () use ($pipe, $errorFile, &$remaining) {
				$chunk = $pipe->read(65536, false);
				$remaining -= strlen($chunk);
				if ($remaining < 0) {
					$this->error = 'External client returned more data than expected';
					return false;
				}
				if ($chunk !== '' && !$pipe->error) {
					return $chunk;
				}
				$pipe->close();
				if ($pipe->error || $pipe->exitCode !== 0) {
					$this->error = $pipe->error ?: trim((string) @file_get_contents($errorFile));
					if ($this->error === '') {
						$this->error = "External client exited with status {$pipe->exitCode}";
					}
					return false;
				}
				if ($remaining > 0) {
					$this->error = 'External client returned incomplete file data';
					return false;
				}
				return '';
			};
			if ($destination !== null) {
				return $this->writeDestination($destination, $nextChunk);
			}
			$data = '';
			while (($chunk = $nextChunk()) !== '') {
				if ($chunk === false) {
					return false;
				}
				$data .= $chunk;
			}
			return $data;
		} finally {
			$pipe->close();
			if (@unlink($errorFile)) {
				unset($this->tempFiles[pathinfo($errorFile, PATHINFO_FILENAME)]);
			}
		}
	}

	/**
	 * Reads the given number of bytes from the archive file/data and moves the
	 * offset pointer forward.
	 *
	 * @param   integer  $num  number of bytes to read
	 * @return  string   the byte string
	 * @throws  \InvalidArgumentException
	 * @throws  \RangeException
	 */
	protected function read($num): string
	{
		if ($num === 0) {
			return '';
		}

		// Check that enough data is available
		$newPos = $this->offset + $num;
		if ($num < 1 || $newPos > $this->length) {
			throw new \InvalidArgumentException("Could not read {$num} bytes from offset {$this->offset}");
		}

		// Read the requested bytes
		if ($this->file && is_resource($this->handle)) {
			$read = fread($this->handle, $num);
		} elseif ($this->data !== '') {
			$read = substr($this->data, $this->tell(), $num);
		}

		// Confirm the read length
		if (!isset($read) || $read === false || (($rlen = strlen($read)) < $num)) {
			$rlen = $rlen ?? 'none';
			$this->error = "Not enough data to read ({$num} bytes requested, {$rlen} available)";
			throw new \RangeException($this->error);
		}

		// Move the data pointer
		$this->offset = $newPos;

		return $read;
	}

	/**
	 * Moves the current offset pointer to a position in the stored data or file
	 * relative to the start position.
	 *
	 * Note that seeking in files past the 2GB limit on 32-bit systems is either
	 * impossible or needs an incredibly slow hack due to the fseek() pointer not
	 * behaving after 2GB. The only real solution here is to use a 64-bit system.
	 *
	 * @param   integer  $pos  new pointer position
	 * @return  void
	 * @throws  \RuntimeException
	 * @throws  \InvalidArgumentException
	 */
	protected function seek($pos): void
	{
		if ($pos > $this->length || $pos < 0) {
			throw new \InvalidArgumentException("Could not seek to {$pos} (max: {$this->length})");
		}

		if ($this->file && is_resource($this->handle)) {
			$max = PHP_INT_MAX;
			$file_pos = $this->start + $pos;
			if ($file_pos >= $max) {
				$this->error = 'The file is too large for this PHP version (> '.self::formatSize($max).')';
				throw new \RuntimeException($this->error);
			}
			if (fseek($this->handle, $file_pos, SEEK_SET) !== 0) {
				$this->error = "Could not seek to byte $file_pos";
				throw new \RuntimeException($this->error);
			}
		}

		$this->offset = $pos;
	}

	/**
	 * Provides the absolute position within the current file/data rather than
	 * the offset relative to the defined start position.
	 *
	 * @return  integer  the absolute file/data position
	 */
	protected function tell(): int
	{
		if ($this->file && is_resource($this->handle)) {
			return ftell($this->handle);
		}

		return $this->start + $this->offset;
	}

	/**
	 * Sets the file/data offset pointer to the starting position.
	 *
	 * @return  void
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	protected function rewind(): void
	{
		if ($this->file && is_resource($this->handle)) {
			rewind($this->handle);
		}
		$this->seek(0);
	}

	/**
	 * Saves the current stored data to a temporary file and returns its name.
	 *
	 * @return  string  path to the temporary file
	 * @throws \RuntimeException
	 */
	protected function createTempDataFile(): string
	{
		if ($this->tempDataFile === null) {
			$this->tempDataFile = $this->writeTempFile($this->data);
		}
		return $this->tempDataFile;
	}

	private $tempDataFile;

	protected function writeTempFile(string $data): string
	{
		$file = $this->createTempFile();
		if (@file_put_contents($file, $data) !== strlen($data)) {
			throw new \RuntimeException('Could not write temporary archive');
		}
		return $file;
	}

	/** tempnam creates a new private file even for identical inputs. */
	protected function createTempFile(): string
	{
		$file = @tempnam(sys_get_temp_dir(), 'rar');
		if ($file === false) {
			throw new \RuntimeException('Could not create temporary file');
		}
		$this->tempFiles[pathinfo($file, PATHINFO_FILENAME)] = $file;
		return $file;
	}

	/**
	 * Deletes any temporary files created by the reader.
	 *
	 * @return  void
	 */
	protected function deleteTempFiles(): void
	{
		foreach ($this->tempFiles as $temp) {
			@unlink($temp);
		}
		$this->tempFiles = [];
		$this->tempDataFile = null;
	}
	
	/** Remove embedded NUL bytes before passing a name to the client. */
	protected function sanitizeString($str)
	{
		return str_replace("\x00", '', $str);
	}

	/**
	 * Resets the instance variables before parsing new data.
	 *
	 * @return  void
	 */
	protected function reset(): void
	{
		$this->close();
		$this->file = '';
		$this->data = '';
		$this->fileSize = 0;
		$this->dataSize = 0;
		$this->start = 0;
		$this->end = 0;
		$this->length = 0;
		$this->offset = 0;
		$this->error = '';
		$this->isFragment = false;
		$this->fileCount = 0;
		$this->markerPosition = null;
		$this->deleteTempFiles();
		clearstatcache();
	}

} // End ArchiveReader class
