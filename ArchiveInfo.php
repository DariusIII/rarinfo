<?php
namespace dariusiii\rarinfo;

use dariusiii\rarinfo\Par2Info;
use dariusiii\rarinfo\RarInfo;
use dariusiii\rarinfo\SfvInfo;
use dariusiii\rarinfo\SrrInfo;
use dariusiii\rarinfo\SzipInfo;
use dariusiii\rarinfo\ZipInfo;

/**
 * ArchiveInfo class.
 *
 * This is an example implementation of a class that provides a facade for all of
 * the archive readers in the library. It will automatically detect any valid file
 * or data type, and parse its contents via delegation to the correct reader. The
 * API should then be identical to the reader's API for any given archive type.
 *
 * It also supports recursively inspecting the contents of any archives packed within
 * other archives (only if uncompressed) via extra methods that either allow chained
 * calls to the embedded archive objects or return a flat list of contents with the
 * source path info included as an extra field. If external clients are configured
 * to extract compressed files, these will be used recursively too.
 *
 * Note that since the class exposes the interfaces of different readers directly,
 * any application using it should add extra checks for expected properties, methods
 * and returned values, depending on the source type and reader interface. In other
 * words, apply duck typing.
 *
 * Example usage:
 *
 * <code>
 *
 *   // Load the archive file or data
 *   $archive = new ArchiveInfo;
 *   $archive->open('./foo.rar'); // or $archive->setData($data);
 *   if ($archive->error) {
 *     echo "Error: {$archive->error}\n";
 *     exit;
 *   }
 *
 *   // Check the archive type
 *   if ($archive->type != ArchiveInfo::TYPE_RAR) {
 *     echo "Source is not a RAR archive\n";
 *     // exit here or continue with duck typing
 *   }
 *
 *   // Check encryption
 *   if (!empty($archive->isEncrypted)) {
 *     echo "Archive is password encrypted\n";
 *     exit;
 *   }
 *
 *   // List the contents of all archives recursively
 *   foreach ($archive->getArchiveFileList() as $file) {
 *     if (isset($file['error'])) {
 *       echo "Error: {$file['error']} (in: {$file['source']})\n";
 *       continue; // skip recursion errors
 *     }
 *     if (!empty($file['pass'])) {
 *       echo "File is passworded: {$file['name']} (in: {$file['source']})\n";
 *       continue; // skip encrypted files
 *     }
 *     if (empty($file['compressed'])) {
 *       echo "Extracting uncompressed file: {$file['name']} from: {$file['source']}\n";
 *       $archive->saveFileData($file['name'], "./dir/{$file['name']}", $file['source']);
 *       // or $data = $archive->getFileData($file['name'], $file['source']);
 *     }
 *   }
 *
 * </code>
 *
 * @author     Hecks
 * @copyright  (c) 2010-2013 Hecks
 * @license    Modified BSD
 * @version    2.4
 */
class ArchiveInfo extends ArchiveReader
{
	/**#@+
	 * Supported archive types.
	 */
	public const TYPE_NONE    = 0x0000;
	public const TYPE_RAR     = 0x0002;
	public const TYPE_ZIP     = 0x0004;
	public const TYPE_SRR     = 0x0008;
	public const TYPE_SFV     = 0x0010;
	public const TYPE_PAR2    = 0x0020;
	public const TYPE_SZIP    = 0x0040;
	
	/**#@-*/
	
	/**
	 * Source path label of the main archive.
	 */
	public const MAIN_SOURCE  = 'main';
	
	/**
	 * The default list of the supported archive reader classes.
	 * @var array
	 */
	protected $readers = [
		self::TYPE_RAR  => RarInfo::class,
		self::TYPE_SRR  => SrrInfo::class,
		self::TYPE_PAR2 => Par2Info::class,
		self::TYPE_ZIP  => ZipInfo::class,
		self::TYPE_SFV  => SfvInfo::class,
		self::TYPE_SZIP => SzipInfo::class,
	];
	
	/**
	 * The current archive file/data type.
	 * @var integer
	 */
	public $type = self::TYPE_NONE;
	
	/**
	 * Sets the list of supported archive reader classes for the current instance,
	 * overriding the defaults. The keys should be valid archive types:
	 *
	 *    $archive->setReaders(array(ArchiveInfo::TYPE_RAR => 'RarInfo'));
	 *
	 * If $recursive is set to true, this list will also be used for all embedded
	 * archives as well. This can be a bit unpredictable, so use with caution, but
	 * it's a convenient way to swap in custom readers or change their order.
	 *
	 * @param   array    $readers    list of reader classes keyed by archive type
	 * @param   boolean  $recursive  apply list to all embedded archives?
	 * @return  void
	 */
	public function setReaders(array $readers, $recursive = false): void
	{
		$this->readers = $readers;
		$this->inheritReaders = $recursive;
		$this->clearArchiveCache();
	}
	
	/**
	 * Sets the list of external clients configured for each reader type to allow
	 * extraction of compressed files. The keys should be valid archive types:
	 *
	 *    $archive->setExternalClients(array(
	 *        ArchiveInfo::TYPE_RAR => 'path_to_unrar_client',
	 *        ArchiveInfo::TYPE_ZIP => 'path_to_unzip_client',
	 *    ));
	 *
	 * Note that extracting embedded encrypted files is not currently supported
	 * due to recursion issues.
	 *
	 * @param   array  $clients  list of external clients
	 * @return  void
	 */
	public function setExternalClients(array $clients): void
	{
		if ($this->reader && method_exists($this->reader, 'setExternalClient')) {
			$this->reader->setExternalClient($clients[$this->type] ?? '');
		}
		
		$this->externalClients = $clients;
		$this->clearArchiveCache();
		if ($this->reader) {
			unset($this->error);
		}
	}
	
	/**
	 * Sets the regex string (minus delimiters and brackets) for filtering valid
	 * archive extensions when inspecting archive contents recursively. This check
	 * can be disabled completely by setting the value to NULL.
	 *
	 * @param   string  $extensions  the regex of archive file extensions
	 * @return  void
	 */
	public function setArchiveExtensions($extensions): void
	{
		$this->extensions = $extensions;
		$this->clearArchiveCache();
	}
	
	public function setMaxReadBytes($bytes): void
	{
		parent::setMaxReadBytes($bytes);
		if ($this->reader) {
			$this->reader->setMaxReadBytes($this->maxReadBytes);
			$this->clearArchiveCache();
		}
	}

	public function setMaxFilenameLength($bytes): void
	{
		parent::setMaxFilenameLength($bytes);
		if ($this->reader) {
			$this->reader->setMaxFilenameLength($this->maxFilenameLength);
			$this->clearArchiveCache();
		}
	}

	private function clearArchiveCache(): void
	{
		$this->archives = [];
		$this->archivesScanned = false;
	}

	/**
	 * Convenience method that outputs a summary list of the archive information,
	 * useful for pretty-printing.
	 *
	 * When called with $full set to true, this method will also return a nested
	 * summary of all the embedded archive contents in the 'archives' field, keyed
	 * to the archive filenames.
	 *
	 * @param   boolean $full return a full summary?
	 *
	 * @return  array    archive summary
	 * @throws \BadMethodCallException
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function getSummary($full = false): array
	{
		$summary = [
			'main_info' => $this->readers[$this->type] ?? 'Unknown',
			'main_type' => $this->type,
			'file_name' => $this->file,
			'file_size' => $this->fileSize,
			'data_size' => $this->dataSize,
			'use_range' => "{$this->start}-{$this->end}",
		];
		if ($this->reader) {
			$args = func_get_args();
			$summary += $this->__call('getSummary', $args);
		}
		if ($full && $this->containsArchive()) {
			$summary['archives'] = $this->getArchiveList(true); // recursive
		}
		if ($this->tempFiles) {
			$summary['temp_files'] = array_keys($this->tempFiles);
		}
		if ($this->error) {
			$summary['error'] = $this->error;
		}
		return $summary;
	}
	
	/**
	 * Returns a list of records for each of the files in the archive by delegation
	 * to the stored reader.
	 *
	 * @return  array  list of file records, empty when no reader is available
	 * @throws \BadMethodCallException
	 */
	public function getFileList(): array
	{
		if ($this->reader) {
			$args = func_get_args();
			return $this->__call('getFileList', $args);
		}
		
		return [];
	}
	
	/**
	 * Returns a list of the parsed data found in the source in human-readable
	 * format (for debugging purposes only).
	 *
	 * @return  array|boolean  parsed data, or false if none available
	 */
	public function getParsedData()
	{
		switch ($this->type) {
			case self::TYPE_RAR:
			case self::TYPE_SRR:
				return $this->reader->getBlocks();
			case self::TYPE_PAR2:
				return $this->reader->getPackets();
			case self::TYPE_ZIP:
				return $this->reader->getRecords();
			case self::TYPE_SZIP:
				return $this->reader->getHeaders();
			case self::TYPE_SFV:
				return $this->reader->getFileList();
			default:
				return false;
		}
	}
	
	/**
	 * Returns the stored archive reader instance for the file/data type.
	 *
	 * @return  ArchiveReader|null
	 */
	public function getReader(): ?ArchiveReader
	{
		return $this->reader;
	}
	
	/**
	 * Determines whether the current archive type can contain other archives
	 * through which it can search recursively.
	 *
	 * @return  boolean
	 */
	public function allowsRecursion(): bool
	{
		return (bool) ($this->type & (self::TYPE_RAR | self::TYPE_ZIP | self::TYPE_SZIP));
	}
	
	/**
	 * Determines whether the current archive contains another archive.
	 *
	 * @return  boolean
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function containsArchive(): bool
	{
		$this->getArchiveList();
		return !empty($this->archives);
	}
	
	/**
	 * Determines whether the current reader can extract files using an external
	 * client.
	 *
	 * @return  boolean
	 */
	public function canExtract(): bool
	{
		return $this->reader && (!empty($this->externalClients[$this->type])
				|| !empty($this->reader->externalClient));
	}
	
	/**
	 * Lists any embedded archives, either as raw ArchiveInfo objects or as file
	 * summaries, and caches the object list locally. The optional filtering of
	 * valid archive extensions can be disabled by first calling:
	 *
	 *    $archive->setArchiveExtensions(null);
	 *
	 * This will mean that all files in the archive will be inspected, regardless
	 * of their extensions - less efficient, more paranoid & probably buggier ;)
	 *
	 * @param   boolean $summary return file summaries?
	 *
	 * @return  array|boolean  list of stored objects/summaries, or false on error
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function getArchiveList($summary = false)
	{
		if (!$this->reader || !$this->allowsRecursion()) {
			return false;
		}
		
		if (!$this->archivesScanned) {
			$archives = [];
			$files = $this->reader->getFileList();
			$counts = array_count_values(array_column($files, 'name'));
			foreach ($files as $file) {
				$name = $file['name'];
				if (!isset($file['range']) || !$this->matchesExtension($name) || $counts[$name] !== 1) {
					continue;
				}
				$archive = $this->archives[$name] ?? $this->openEmbeddedArchive($file);
				if ($archive->type !== self::TYPE_NONE || empty($archive->readers)) {
					$archives[$name] = $archive;
				}
			}
			$this->archives = $archives;
			$this->archivesScanned = true;
		}
		if ($summary) {
			$ret = [];
			foreach ($this->archives as $name => $archive) {
				$ret[$name] = $archive->getSummary(true); // recursive
			}
			return $ret;
		}
		
		return $this->archives;
	}
	
	/**
	 * Returns an ArchiveInfo object for an embedded archive file with the contents
	 * analyzed (initially without recursion). Calls to this method can also be
	 * chained together to navigate the tree, e.g.:
	 *
	 *    $rar->getArchive('parent.rar')->getArchive('child.zip')->getFileList();
	 *
	 * @param   string $filename the embedded archive filename
	 *
	 * @return  ArchiveInfo|boolean  false if an object can't be returned
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function getArchive($filename)
	{
		if (!$this->reader || !$this->allowsRecursion()) {
			return false;
		}
		
		// Check the cache first
		if (isset($this->archives[$filename])) {
			return $this->archives[$filename];
		}
		
		$file = $this->reader->getFileInfo($filename);
		if (!isset($file['range'])) {
			return false;
		}
		$archive = $this->openEmbeddedArchive($file);
		if ($this->matchesExtension($filename) && ($archive->type !== self::TYPE_NONE || empty($archive->readers))) {
			$this->archives[$filename] = $archive;
		}
		return $archive;
	}

	private function matchesExtension($filename): bool
	{
		return !$this->extensions || preg_match("/^({$this->extensions})$/", pathinfo($filename, PATHINFO_EXTENSION));
	}

	private function openEmbeddedArchive(array $file): self
	{
		$archive = new self;
		$archive->externalClients = $this->externalClients;
		$archive->extensions = $this->extensions;
		$archive->setMaxReadBytes($this->maxReadBytes);
		$archive->setMaxFilenameLength($this->maxFilenameLength);
		if ($this->inheritReaders) {
			$archive->setReaders($this->readers, true);
		}

		if (!empty($file['compressed']) && empty($file['pass']) && $this->canExtract()) {
			$temp = $this->createTempFile();
			if ($this->reader->extractFile($file['name'], $temp) === false) {
				$archive->error = $this->reader->error ?: 'Could not extract embedded archive';
				$archive->readers = [];
			} else {
				$archive->open($temp, $this->isFragment);
			}
			return $archive;
		}

		if (!empty($file['compressed']) || !empty($file['pass'])) {
			$archive->readers = [];
		}
		$range = explode('-', $file['range']);
		if ($this->file) {
			$archive->open($this->file, $this->isFragment, $range);
		} else {
			$archive->setData($this->data, $this->isFragment, $range);
		}

		if (!empty($archive->isEncrypted) || !empty($file['pass'])) {
			$archive->error = 'The archive is encrypted and cannot be read';
		} elseif (!empty($file['compressed'])) {
			$archive->error = 'The archive is compressed and cannot be read';
		}
		return $archive;
	}

	/**
	 * Returns a flat list of all the files stored in the top-level archive and
	 * any nested archives, with the source path info appended to each item.
	 *
	 * @param   boolean     $recurse list all archive contents recursively?
	 * @param   string|bool $all     include all supported archive file lists?
	 * @param   string      $source  [ignore, for internal use only]
	 *
	 * @return  array|boolean  the flat archive file list, or false on error
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function getArchiveFileList(bool $recurse = true, $all = false, ?string $source = null)
	{
		if (!$this->reader) {
			return false;
		}
		$ret = [];
		
		// Start with the main parent
		if ($source === null) {
			$source = self::MAIN_SOURCE;
			if ($ret = $this->reader->getFileList()) {
				$ret = $this->flattenFileList($ret, $source, $all);
			}
		}
		
		// Merge each archive file list
		if ($recurse && $this->containsArchive()) {
			foreach ($this->getArchiveList() as $name => $archive) {
				
				// Only include the file lists of types that allow recursion?
				if (empty($archive->error) && !$all && !$archive->allowsRecursion()) {
					continue;
				}
				$branch = $source.' > '.$name;
				
				// We should append any errors
				if ($archive->error || !($files = $archive->reader->getFileList())) {
					$error = $archive->error ? : 'No files found';
					$ret[] = ['error' => $error, 'source' => $branch];
					continue;
				}
				
				// Otherwise merge recursively
				foreach ($this->flattenFileList($files, $branch, $all) as $entry) {
					$ret[] = $entry;
				}
				if ($archive->containsArchive()) {
					foreach ($archive->getArchiveFileList(true, $all, $branch) as $entry) {
						$ret[] = $entry;
					}
				}
			}
		}
		
		return $ret;
	}
	
	/**
	 * Retrieves the archive reader object described by the given source path string.
	 *
	 * @param   string|array $source archive source path of the file
	 *
	 * @return  ArchiveReader|boolean  archive reader object, or false on error
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function getArchiveFromSource($source)
	{
		if (is_string($source)) {
			$source = explode(' > ', $source);
		}
		if (!$this->reader || !is_array($source) || !$source) {
			return false;
		}
		$archive = $this;
		if (reset($source) === self::MAIN_SOURCE) {
			array_shift($source);
		}
		foreach ($source as $file) {
			if (!is_string($file) || $file === '') {
				return false;
			}
			$archive = $archive->getArchive($file);
			if (!$archive || !$archive->reader) {
				return false;
			}
		}
		return $archive;
	}
	
	/**
	 * Retrieves the raw data for the given filename and optionally the archive
	 * source (e.g. 'main' or 'main > child.rar', etc.).
	 *
	 * @param   string $filename name of the file to extract
	 * @param   string $source   archive source path of the file
	 *
	 * @return  string|boolean  file data, or false on error
	 * @throws \InvalidArgumentException
	 * @throws \RangeException
	 * @throws \RuntimeException
	 */
	public function getFileData($filename, $source = self::MAIN_SOURCE)
	{
		return $this->readFromSource($source, $filename);
	}
	
	/**
	 * Saves the raw data for the given filename and optionally archive source path
	 * to the given destination (e.g. 'main' or 'main > child.rar', etc.).
	 *
	 * @param   string $filename    name of the file to extract
	 * @param   string $destination full path of the file to create
	 * @param   string $source      archive source path of the file
	 *
	 * @return  integer|boolean  number of bytes saved or false on error
	 * @throws \InvalidArgumentException
	 * @throws \RangeException
	 * @throws \RuntimeException
	 */
	public function saveFileData($filename, $destination, $source = self::MAIN_SOURCE)
	{
		return $this->readFromSource($source, $filename, $destination);
	}

	private function readFromSource($source, $filename, $destination = null)
	{
		$archive = $this->getArchiveFromSource($source);
		if (!$archive || !$archive->allowsRecursion()) {
			$this->error = 'Not a valid archive source';
			return false;
		}
		$reader = $archive->reader;
		$result = $destination === null
			? $reader->getFileData($filename)
			: $reader->saveFileData($filename, $destination);
		if ($result === false) {
			$this->error = $reader->error ?: "Could not find file info for: ({$filename})";
		} else {
			unset($this->error);
		}
		return $result;
	}

	/**
	 * Extracts a compressed or encrypted file using one of the configured external
	 * clients, optionally returning the data or saving it to file.
	 *
	 * For stored, unencrypted entries getFileData() and saveFileData() avoid
	 * invoking an external client.
	 *
	 * @param   string $filename    name of the file to extract
	 * @param   string $destination full path of the file to create
	 * @param   string $password    password to use for decryption
	 * @param   string $source      archive source path of the file to extract
	 *
	 * @return  mixed   extracted data, number of bytes saved or false on error
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	public function extractFile(string $filename, ?string $destination = null, ?string $password = null, string $source = self::MAIN_SOURCE)
	{
		// Check that a valid reader is available
		if (!($archive = $this->getArchiveFromSource($source)) || !($reader = $archive->reader)) {
			$this->error = "Not a valid archive source: {$source}";
			return false;
		}
		if (!method_exists($reader, 'extractFile')) {
			$this->error = get_class($reader).' does not support the extractFile() method';
			return false;
		}
		
		// Get the result of the extraction
		$result = $reader->extractFile($filename, $destination, $password);
		if ($reader->error) {
			$this->error = $reader->error;
			return false;
		}
		unset($this->error);
		
		return $result;
	}
	
	/**
	 * Class destructor, cleanly removes any archive reader references.
	 *
	 * @return  void
	 */
	public function __destruct()
	{
		$this->reset();
		parent::__destruct();
	}
	
	/**
	 * Returns the position of the first archive marker/signature in the stored
	 * data or file by delegation to the stored reader.
	 *
	 * @return  mixed  Marker position, or false if marker is missing
	 */
	public function findMarker()
	{
		if ($this->reader) {
			return $this->reader->findMarker();
		}
		
		return false;
	}
	
	/**
	 * Magic method for accessing the properties of the stored reader.
	 *
	 * @param   string $name the property name
	 *
	 * @return  mixed   the property value
	 * @throws \LogicException
	 * @throws \RuntimeException
	 */
	public function __get($name)
	{
		if ($this->reader && isset($this->reader->$name)) {
			return $this->reader->$name;
		}
		
		return parent::__get($name);
	}
	
	/**
	 * Magic method for testing whether properties of the stored reader are set.
	 * Note that if called via empty(), if the method returns TRUE a second call
	 * is made to __get() to test if the actual value is false.
	 *
	 * @param   string  $name  the property name
	 * @return  boolean
	 */
	public function __isset($name)
	{
		if ($this->reader) {
			return isset($this->reader->$name);
		}
		
		return false;
	}
	
	/**
	 * Magic method for delegating method calls to the stored reader.
	 *
	 * @param   string  $method  the method name
	 * @param   array   $args    the method arguments
	 * @return  mixed   result of the delegated method call
	 * @throws  \BadMethodCallException
	 */
	public function __call($method, $args)
	{
		if (!$this->reader) {
			throw new \BadMethodCallException(get_class($this) . "::$method() is not defined");
		}
		
		switch (count($args)) {
			case 0:
				return $this->reader->$method();
			case 1:
				return $this->reader->$method($args[0]);
			case 2:
				return $this->reader->$method($args[0], $args[1]);
			case 3:
				return $this->reader->$method($args[0], $args[1], $args[2]);
			default:
				return call_user_func_array([$this->reader, $method], $args);
		}
	}
	
	/**
	 * The stored archive reader instance.
	 * @var ArchiveReader
	 */
	protected $reader;
	
	/**
	 * Cached list of any embedded archive objects.
	 * @var array
	 */
	protected $archives = [];
	
	/**
	 * Should any embedded archives inherit the readers list from this instance?
	 * @var boolean
	 */
	protected $inheritReaders = false;
	
	/**
	 * List of any external clients to use for extraction.
	 * @var array
	 */
	public $externalClients = [];
	
	private $archivesScanned = false;

	/**
	 * The regex for filtering any valid archive extensions.
	 * @var string
	 */
	protected $extensions = 'rar|r[0-9]+|zip|srr|par2|sfv|7z|[0-9]+';
	
	/**
	 * Parses the source file/data by delegation to one of the configured readers,
	 * or returns false if the source is not a supported type.
	 *
	 * @return  boolean  false if parsing fails
	 */
	protected function analyze(): bool
	{
		// Create a reader to handle the file/data
		if ($this->createReader() === false || $this->findMarker() === false) {
			$this->error = 'Source is not a supported archive type';
			$this->close();
			return false;
		}
		
		// Delegate some properties to the reader
		unset($this->markerPosition, $this->fileCount, $this->error);
		
		// Let the reader handle any files
		if ($this->file) {
			$this->close();
		}
		
		return true;
	}
	
	/**
	 * Creates a reader instance for parsing the source file/data and stores it
	 * locally for any later delegation.
	 *
	 * Each reader in the configured order tries to parse the source file/data and
	 * find a valid marker/signature for its type. Where more than one marker is
	 * present - such as with embedded archives - the reader that finds the earliest
	 * marker will be used as the delegate.
	 *
	 * @return  boolean  false if no reader could parse the source
	 */
	protected function createReader(): bool
	{
		$range = [$this->start, $this->end];
		
		$open = function ($reader) use ($range) {
			return $this->file
				? $reader->open($this->file, $this->isFragment, $range)
				: $reader->setData($this->data, $this->isFragment, $range);
		};

		foreach ($this->readers as $type => $class) {
			// Probe without external clients. A client for another format may be unavailable.
			$reader = new $class;
			$reader->setMaxReadBytes($this->maxReadBytes);
			$reader->setMaxFilenameLength($this->maxFilenameLength);
			if (!$open($reader) || $reader->error) {
				continue;
			}
			
			// Store the reader with the earliest marker
			if (($marker = $reader->findMarker()) !== false) {
				$start = $start ?? $marker;
				if ($marker <= $start) {
					$start = $marker;
					$this->reader = $reader;
					$this->type = $type;
				}
				if ($start === 0) {
					break;
				}
			}
		}
		
		if (!$this->reader) {
			return false;
		}
		$client = $this->externalClients[$this->type] ?? '';
		if ($client && method_exists($this->reader, 'setExternalClient')) {
			$this->reader->setExternalClient($client);
			// Only a compressed, unencrypted 7z header needs a second pass with the client.
			// Encrypted headers must remain identifiable without a password.
			if ($this->reader instanceof SzipInfo && !$this->reader->isEncrypted
				&& $this->reader->getSummary()['enc_header'] && !$open($this->reader)) {
				$this->reader = null;
				$this->type = self::TYPE_NONE;
				return false;
			}
		}
		return true;
	}
	
	/**
	 * Helper method that flattens a file list that may have children, removes keys
	 * and re-indexes, then adds a source path field to each item.
	 *
	 * @param   array    $files   the file list to flatten
	 * @param   string   $source  the current source path info
	 * @param   boolean  $all     should any child lists be included?
	 * @return  array  the flat file list
	 */
	protected function flattenFileList(array $files, $source, $all = false): array
	{
		$files = array_values($files);
		$children = [];
		foreach ($files as &$file) {
			$file['source'] = $source;
			if ($source !== self::MAIN_SOURCE) {
				unset($file['next_offset']);
			}
			if ($all && !empty($file['files'])) {
				foreach ($file['files'] as $child) {
					$child['source'] = $source . ' > ' . $file['name'];
					unset($child['next_offset']);
					$children[] = $child;
				}
			}
		}
		unset($file);
		
		if (!empty($children)) {
			$files = array_merge($files, $children);
		}
		
		return $files;
	}
	
	/**
	 * Resets the instance variables before parsing new data.
	 *
	 * @return  void
	 */
	protected function reset(): void
	{
		$this->reader = null;
		foreach ($this->archives as $archive) {
			$archive->reset();
		}
		parent::reset();
		$this->clearArchiveCache();
		$this->type = self::TYPE_NONE;
	}
	
} // End ArchiveInfo class
