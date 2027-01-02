<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;
use YoutubeDl\Entity\Extractor;
use YoutubeDl\Entity\Mso;
use YoutubeDl\Entity\SubListItem;
use YoutubeDl\Entity\Thumbnail;
use YoutubeDl\Entity\Video;
use YoutubeDl\Entity\VideoCollection;
use YoutubeDl\Exception\MsoNotParsableException;
use YoutubeDl\Exception\NoDownloadPathProvidedException;
use YoutubeDl\Exception\NoUrlProvidedException;
use YoutubeDl\Metadata\DefaultMetadataReader;
use YoutubeDl\Metadata\MetadataReaderInterface;
use YoutubeDl\Options;
use YoutubeDl\Process\ArgvBuilder;
use YoutubeDl\Process\DefaultProcessBuilder;
use YoutubeDl\Process\ProcessBuilderInterface;
use YoutubeDl\Process\TableParser;

class Pr0verterYoutubeDl
{
    public const PROGRESS_PATTERN = '#\[download\]\s+(?<percentage>\d+(?:\.\d+)?%)\s+of\s+(?<size>~?\s*\d+(?:\.\d+)?(?:K|M|G|T)?i?B)(?:\s+at\s+(?<speed>\d+(?:\.\d+)?(?:K|M|G|T)?i?B/s|Unknown(?: B/s| speed)))?(?:\s+ETA\s+(?<eta>[\d:]{2,8}|Unknown(?: ETA)?))?(?:\s+in\s+(?<totalTime>[\d:]{2,8}))?#i';

    private ProcessBuilderInterface $processBuilder;

    private MetadataReaderInterface $metadataReader;

    private Filesystem $filesystem;

    /**
     * @var non-empty-string|null
     */
    private ?string $binPath = null;

    /**
     * @var non-empty-string|null
     */
    private ?string $pythonPath = null;

    /**
     * @var callable
     */
    private $progress;

    /**
     * @var callable
     */
    private $debug;

    /**
     * @var callable(string): void
     */
    private $stage;

    /**
     * @var array<int, string>
     */
    private array $extraArgs = [];

    private ?float $timeout = null;

    private ?string $configLocation = null;

    public function __construct(?ProcessBuilderInterface $processBuilder = null, ?MetadataReaderInterface $metadataReader = null, ?Filesystem $filesystem = null)
    {
        $this->processBuilder = $processBuilder ?? new DefaultProcessBuilder;
        $this->metadataReader = $metadataReader ?? new DefaultMetadataReader;
        $this->filesystem = $filesystem ?? new Filesystem;
        $this->progress = static function (?string $progressTarget, string $percentage, string $size, ?string $speed, ?string $eta, ?string $totalTime): void {};
        $this->debug = static function (string $type, string $buffer): void {};
        $this->stage = static function (string $stage): void {};
    }

    /**
     * The phase the last line of yt-dlp output in $buffer belongs to:
     * reading_page, downloading, merging, extracting_audio or post_processing.
     */
    public static function detectStage(string $buffer): ?string
    {
        $stage = null;

        foreach (preg_split('/\R/', $buffer) ?: [] as $line) {
            $stage = match (true) {
                preg_match('/^\[download] Destination: /', $line) === 1 => 'downloading',
                preg_match('/^\[(Merger|ffmpeg)] Merging formats/', $line) === 1 => 'merging',
                preg_match('/^\[ExtractAudio] /', $line) === 1 => 'extracting_audio',
                preg_match('/^\[(VideoConvertor|VideoRemuxer|Fixup\w+|Metadata|EmbedSubtitle|SubtitlesConvertor)] /', $line) === 1 => 'post_processing',
                preg_match('/^\[[\w:]+] [^:]+: (Downloading|Extracting)/', $line) === 1,
                preg_match('/^\[[\w:]+] Extracting URL/', $line) === 1 => 'reading_page',
                default => $stage,
            };
        }

        return $stage;
    }

    /**
     * Maximum runtime of a yt-dlp download in seconds, null for no limit.
     */
    public function setTimeout(?float $timeout): self
    {
        $this->timeout = $timeout;

        return $this;
    }

    /**
     * A yt-dlp config file that is read in spite of --ignore-config. Ignored
     * when the file does not exist.
     */
    public function setConfigLocation(?string $configLocation): self
    {
        $this->configLocation = $configLocation;

        return $this;
    }

    /**
     * @param  non-empty-string|null  $binPath
     */
    public function setBinPath(?string $binPath): self
    {
        $this->binPath = $binPath;

        return $this;
    }

    /**
     * @param  non-empty-string|null  $pythonPath
     */
    public function setPythonPath(?string $pythonPath): self
    {
        $this->pythonPath = $pythonPath;

        return $this;
    }

    public function onProgress(callable $onProgress): self
    {
        $this->progress = $onProgress;

        return $this;
    }

    /**
     * Called with the phase yt-dlp is in (see detectStage()) whenever a line
     * names one, so the UI can say more than "downloading".
     *
     * @param  callable(string): void  $onStage
     */
    public function onStage(callable $onStage): self
    {
        $this->stage = $onStage;

        return $this;
    }

    public function debug(callable $debug): self
    {
        $this->debug = $debug;

        return $this;
    }

    /**
     * @param  array<int, string>  $args
     */
    public function withExtraArgs(array $args): self
    {
        $this->extraArgs = array_merge($this->extraArgs, $args);

        return $this;
    }

    public function resolveSubtitlePath(string $videoPath): ?string
    {
        $base = pathinfo($videoPath, PATHINFO_DIRNAME) . '/' . pathinfo($videoPath, PATHINFO_FILENAME);

        foreach (['de', 'en'] as $lang) {
            $manual = "{$base}.{$lang}.srt";
            if (file_exists($manual)) {
                return $manual;
            }
        }

        foreach (['de', 'en'] as $lang) {
            $matches = glob("{$base}.{$lang}*.srt") ?: [];
            if ($matches !== []) {
                return $matches[0];
            }
        }

        return null;
    }

    public function download(Options $options): VideoCollection
    {
        $urls = $options->getUrl();

        if ($urls === []) {
            throw new NoUrlProvidedException('Missing configured URL to download.');
        }

        if ($options->getDownloadPath() === null) {
            throw new NoDownloadPathProvidedException('Missing configured downloadPath option.');
        }

        $proxy = $this->startProxy();

        try {
            return $this->run($options, $proxy);
        } finally {
            $proxy?->stop();
        }
    }

    /**
     * Resolve the absolute path to the JPG thumbnail yt-dlp wrote next to a downloaded video.
     *
     * Returns null when no companion .jpg exists (e.g. extractor produced no cover, or audio-only).
     */
    public function getThumbnailPath(string $videoFullPath): ?string
    {
        $candidate = preg_replace('/\.[^.]+$/', '.jpg', $videoFullPath);

        return ($candidate !== null && is_file($candidate)) ? $candidate : null;
    }

    /**
     * @param  non-empty-string  $url
     * @return list<Thumbnail>
     */
    public function listThumbnails(string $url): array
    {
        $process = $this->processBuilder->build($this->binPath, $this->pythonPath, ['--list-thumbnails', $url]);
        $process->mustRun();

        $data = explode("\n", $process->getOutput());
        $parsing = null;
        $header = '';
        $rows = [];

        foreach ($data as $line) {
            if ($line === '') {
                continue;
            }

            if (str_starts_with($line, '[info] Thumbnails for')) {
                $parsing = 'table_header';
            } elseif ($parsing === 'table_header') {
                $header = $line;
                $parsing = 'thumbnails';
            } elseif ($parsing === 'thumbnails') {
                $rows[] = $line;
            }
        }

        return array_map(static fn (array $row) => new Thumbnail($row), TableParser::parse($header, $rows));
    }

    /**
     * @return SubListItem[]
     */
    public function listSubs(string $url): array
    {
        $process = $this->processBuilder->build($this->binPath, $this->pythonPath, ['--list-subs', $url]);
        $process->mustRun();

        $data = explode("\n", $process->getOutput());
        $parsing = null;
        $header = '';
        $autoCaptionRows = [];
        $subtitleRows = [];

        foreach ($data as $line) {
            if ($line === '') {
                continue;
            }

            if (str_contains($line, 'Available automatic captions for')) {
                $parsing = 'auto_caption';
            } elseif (str_contains($line, 'Available subtitles for')) {
                $parsing = 'subtitles';
            } elseif (str_contains($line, 'has no automatic captions') || str_contains($line, 'has no subtitles')) {
                $parsing = null;
            } elseif (str_contains($line, 'Language')) {
                $header = $line;
            } elseif ($parsing !== null) {
                if ($parsing === 'auto_caption') {
                    $autoCaptionRows[] = $line;
                } else {
                    $subtitleRows[] = $line;
                }
            }
        }

        $list = [];
        foreach (TableParser::parse($header, $autoCaptionRows) as $row) {
            $list[] = new SubListItem([
                'language' => $row['language'],
                'formats' => explode(', ', $row['formats']),
                'auto_caption' => true,
            ]);
        }

        foreach (TableParser::parse($header, $subtitleRows) as $row) {
            $list[] = new SubListItem([
                'language' => $row['language'],
                'formats' => explode(', ', $row['formats']),
                'auto_caption' => false,
            ]);
        }

        return $list;
    }

    /**
     * @return Extractor[]
     */
    public function getExtractorsList(): array
    {
        $process = $this->processBuilder->build($this->binPath, $this->pythonPath, ['--list-extractors']);
        $process->mustRun();

        return array_map(static fn (string $extractor) => new Extractor(['title' => $extractor]), array_filter(explode("\n", $process->getOutput())));
    }

    /**
     * @return Mso[]
     *
     * @todo: use TableParser
     */
    public function getMultipleSystemOperatorsList(): array
    {
        $process = $this->processBuilder->build($this->binPath, $this->pythonPath, ['--ap-list-mso']);
        $process->mustRun();

        $output = explode("\n", $process->getOutput());

        if (count($output) <= 2) {
            return [];
        }

        unset($output[0]); // Remove "Supported TV Providers:" line
        // Calculate how much space "mso" takes on the line
        $msoWidth = strpos($output[1], 'mso name');
        if ($msoWidth === false) {
            throw new MsoNotParsableException('Cannot properly parse Multiple System Operators list');
        }
        unset($output[1]);

        $list = [];

        foreach ($output as $line) {
            if ($line === '') {
                continue;
            }

            $code = trim(substr($line, 0, $msoWidth));
            $name = substr($line, $msoWidth);

            $list[] = new Mso(['code' => $code, 'name' => $name]);
        }

        return $list;
    }

    private function run(Options $options, ?DownloadProxy $proxy): VideoCollection
    {
        $arguments = [
            '--ignore-errors',
            '--write-info-json',
            // Files are named after the conversion, so a playlist's metadata
            // (X posts, carousels) would take the video's file name.
            '--no-write-playlist-metafiles',
            '--write-thumbnail',
            '--convert-thumbnails',
            'jpg',
            ...$this->configLocationArgs(),
            ...$this->extraArgs,
            ...$this->proxyArgs($proxy),
            ...ArgvBuilder::build($options),
        ];

        $parsedData = [];
        $currentVideo = null;
        $progressTarget = null;

        $process = $this->processBuilder->build($this->binPath, $this->pythonPath, $arguments);
        $process->setTimeout($this->timeout);
        $process->run(function (string $type, string $buffer) use (&$currentVideo, &$parsedData, &$progressTarget): void {
            ($this->debug)($type, $buffer);

            if (preg_match('/\[(?<extractor>.+)]\s(?<id>.+):\sDownloading (pc )?webpage/', $buffer, $match) === 1) {
                if ($currentVideo !== null) {
                    $parsedData[] = $currentVideo;
                    $currentVideo = null;
                }

                $currentVideo['extractor'] = $match['extractor'];
                $currentVideo['id'] = $match['id'];
            }

            if (preg_match('/\[download] File is (larger|smaller) than (min|max)-filesize/', $buffer, $match) === 1) {
                $currentVideo['error'] = trim(substr($buffer, 11));
            } elseif (str_starts_with($buffer, 'ERROR:')) {
                $currentVideo['error'] = trim(substr($buffer, 6));
            }

            if (preg_match('/Writing video( description)? metadata as JSON to:\s(?<metadataFile>.+)/', $buffer, $match) === 1) {
                $currentVideo['metadataFile'] = $match['metadataFile'];
            }

            if (preg_match('/\[(ffmpeg|Merger)] Merging formats into "(?<file>.+)"/', $buffer, $match) === 1) {
                $currentVideo['fileName'] = $match['file'];
            } elseif (preg_match('/\[(download|ffmpeg|ExtractAudio)] Destination: (?<file>.+)/', $buffer, $match) === 1 || preg_match('/\[download] (?<file>.+) has already been downloaded/', $buffer, $match) === 1) {
                $currentVideo['fileName'] = $match['file'];
            }

            // A buffer often holds several lines ("100 %" followed by "Merging
            // formats"); line by line, target, progress and phase keep their order.
            foreach (preg_split('/\R/', $buffer) ?: [] as $line) {
                if (preg_match('/\[(download|ffmpeg|ExtractAudio)] Destination: (?<file>.+)/', $line, $match) === 1 || preg_match('/\[download] (?<file>.+) has already been downloaded/', $line, $match) === 1) {
                    $progressTarget = basename(trim($match['file']));
                }

                $stage = self::detectStage($line);
                if ($stage !== null) {
                    ($this->stage)($stage);
                }

                if (preg_match_all(static::PROGRESS_PATTERN, $line, $matches, PREG_SET_ORDER) !== false && $matches !== []) {
                    foreach ($matches as $progressMatch) {
                        ($this->progress)($progressTarget, $progressMatch['percentage'], preg_replace('/\s+/', '', $progressMatch['size']), $progressMatch['speed'] ?? null, $progressMatch['eta'] ?? null, $progressMatch['totalTime'] ?? null);
                    }
                }
            }
        });

        if ($currentVideo !== null && ! in_array($currentVideo, $parsedData, true)) {
            $parsedData[] = $currentVideo;
        }

        $videos = [];
        $metadataFiles = [];

        foreach ($parsedData as $parsedRow) {
            if (isset($parsedRow['error'])) {
                $videos[] = new Video([
                    'error' => $parsedRow['error'],
                    'extractor' => $parsedRow['extractor'] ?? 'generic',
                ]);
            } elseif (isset($parsedRow['metadataFile'])) {
                $metadataFile = $parsedRow['metadataFile'];
                $metadataFiles[] = $metadataFile;
                $metadata = $this->metadataReader->read($metadataFile);
                if (isset($parsedRow['fileName'])) {
                    $metadata['_filename'] = $parsedRow['fileName'];
                    $metadata['file'] = new SplFileInfo($metadata['_filename']);
                }
                $metadata['metadataFile'] = new SplFileInfo($metadataFile);

                $videos[] = new Video($metadata);
            }
        }

        if ($options->getCleanupMetadata()) {
            $this->filesystem->remove($metadataFiles);
        }

        $this->extraArgs = [];

        return new VideoCollection($videos);
    }

    /**
     * @return array<int, string>
     */
    private function configLocationArgs(): array
    {
        if ($this->configLocation === null || ! is_file($this->configLocation)) {
            return [];
        }

        return ['--config-locations', $this->configLocation];
    }

    /**
     * Null when it is switched off or the config file names a proxy of its
     * own: yt-dlp takes only one, and that one leaves the server's network.
     */
    private function startProxy(): ?DownloadProxy
    {
        if (! config('converter.download.guard_network')) {
            return null;
        }

        if ($this->configOption('--proxy') !== null) {
            Log::warning('The yt-dlp config sets its own proxy, internal addresses are not blocked after redirects');

            return null;
        }

        // These now have to apply to the proxy, which makes the connections.
        return DownloadProxy::start(
            $this->configOption('--source-address'),
            match (true) {
                $this->configOption('-4', '--force-ipv4') !== null => 4,
                $this->configOption('-6', '--force-ipv6') !== null => 6,
                default => null,
            },
        );
    }

    /**
     * @return list<string>
     */
    private function proxyArgs(?DownloadProxy $proxy): array
    {
        if ($proxy === null) {
            return [];
        }

        $bindsAddress = $this->configOption('--source-address', '-4', '--force-ipv4', '-6', '--force-ipv6') !== null;

        return [
            '--proxy', $proxy->url,
            // Overrules the config file, which would keep yt-dlp from reaching
            // the proxy on this machine.
            ...($bindsAddress ? ['--source-address', '127.0.0.1'] : []),
        ];
    }

    /**
     * The value of an option in the config file, an empty string for one
     * without a value, null when none of the names is there.
     */
    private function configOption(string ...$names): ?string
    {
        if ($this->configLocationArgs() === []) {
            return null;
        }

        $pattern = '/^[ \t]*(?:' . implode('|', array_map(preg_quote(...), $names)) . ')(?:[ \t=]+["\']?([^"\'\s]*))?/m';

        return preg_match($pattern, (string) file_get_contents($this->configLocation), $match) === 1
            ? $match[1] ?? ''
            : null;
    }
}
