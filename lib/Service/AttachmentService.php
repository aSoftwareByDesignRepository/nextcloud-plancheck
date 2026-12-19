<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Service;

use OCA\PlanCheck\Db\Attachment;
use OCA\PlanCheck\Db\AttachmentMapper;
use OCA\PlanCheck\Db\Board;
use OCA\PlanCheck\Db\Card;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\ValidationException;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException as FilesNotFound;
use OCP\IConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Card attachments (FM-06, §12): extension AND finfo-MIME allowlists
 * (client-provided type is ignored), dangerous/double extensions
 * blocked, ≤ instance-configured size (default 25 MB), stored in the
 * uploader's Files area under plancheck/card-<id>/, NEVER served inline
 * (downloads are attachment disposition — NN-11), display names
 * sanitized. `files_antivirus` handling (§12 "honor when installed,
 * degrade gracefully"): uploads go exclusively through the Files API
 * (never raw storage paths), so when the antivirus app is installed its
 * storage-wrapper scanning applies to these writes automatically — the
 * ticketcheck pattern — and when it is absent uploads simply proceed.
 * No hard dependency, no app-private AV check to drift.
 */
class AttachmentService
{
	private const ALLOWED_EXTENSIONS = [
		'pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'txt', 'md', 'csv', 'rtf',
		'zip', '7z', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
		'odt', 'ods', 'odp', 'mp3', 'mp4', 'mov', 'log', 'json', 'svg', 'html', 'htm',
	];

	private const BLOCKED_INNER_EXTENSIONS = [
		'php', 'phtml', 'phar', 'exe', 'sh', 'bash', 'js',
		'jar', 'war', 'com', 'bat', 'cmd', 'ps1', 'dll', 'so',
	];

	public function __construct(
		private readonly AttachmentMapper $attachmentMapper,
		private readonly IRootFolder $rootFolder,
		private readonly IConfig $config,
		private readonly ActivityService $activity,
		private readonly ITimeFactory $timeFactory,
		private readonly LoggerInterface $logger,
	) {
	}

	public function maxBytes(): int
	{
		$mb = (int)$this->config->getAppValue('plancheck', 'attachment_max_mb', '25');
		return max(1, $mb) * 1024 * 1024;
	}

	/**
	 * @param array{tmp_name?: string, name?: string, size?: int} $file $_FILES-shaped entry
	 */
	public function upload(Card $card, Board $board, string $uploaderUid, array $file): Attachment
	{
		$tmpName = (string)($file['tmp_name'] ?? '');
		$originalName = (string)($file['name'] ?? '');
		$size = (int)($file['size'] ?? 0);
		if ($tmpName === '' || !is_uploaded_file($tmpName)) {
			throw new ValidationException(['file' => 'upload_missing']);
		}
		$extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
		$this->assertExtensionAllowed($originalName, $extension);
		if ($size <= 0 || $size > $this->maxBytes()) {
			throw new ValidationException(['file' => 'file_too_large']);
		}
		$finfo = new \finfo(FILEINFO_MIME_TYPE);
		$mime = (string)$finfo->file($tmpName);
		if (!$this->mimeAllowedFor($extension, $mime)) {
			throw new ValidationException(['file' => 'mime_not_allowed']);
		}

		$storageName = bin2hex(random_bytes(16)) . '.' . $extension;
		$folderPath = 'plancheck/card-' . (int)$card->getId();
		$userFolder = $this->rootFolder->getUserFolder($uploaderUid);
		if (!$userFolder->nodeExists($folderPath)) {
			$userFolder->newFolder($folderPath);
		}
		$folder = $userFolder->get($folderPath);
		$target = $folder->newFile($storageName);
		$target->putContent(file_get_contents($tmpName));

		$attachment = new Attachment();
		$attachment->setCardId((int)$card->getId());
		$attachment->setFileRef((string)$target->getId());
		$attachment->setDisplayName(self::safeDisplayName($originalName));
		$attachment->setMime($mime);
		$attachment->setSize((int)$target->getSize());
		$attachment->setUploadedBy($uploaderUid);
		$attachment->setCreatedAt($this->now());
		$attachment = $this->attachmentMapper->insert($attachment);
		$this->activity->record($board, (int)$card->getId(), $uploaderUid, 'attachment_added', [
			'attachmentId' => (int)$attachment->getId(),
			'displayName' => (string)$attachment->getDisplayName(),
		]);
		return $attachment;
	}

	public function resolveFile(Attachment $attachment): File
	{
		$files = $this->rootFolder->getUserFolder((string)$attachment->getUploadedBy())
			->getById((int)$attachment->getFileRef());
		$file = $files[0] ?? null;
		if ($file === null) {
			throw new NotFoundException();
		}
		return $file;
	}

	public function delete(Attachment $attachment, Card $card, Board $board, string $actorUid): void
	{
		try {
			$this->resolveFile($attachment)->delete();
		} catch (\Throwable $e) {
			// best-effort: the file may already be gone from Files; the
			// metadata removal below still proceeds, and a real failure is
			// visible in the log for the operator.
			$this->logger->warning('PlanCheck attachment blob delete failed', ['attachmentId' => (int)$attachment->getId(), 'exception' => $e]);
		}
		$attachment->setDeletedAt($this->now());
		$this->attachmentMapper->update($attachment);
		$this->activity->record($board, (int)$card->getId(), $actorUid, 'attachment_deleted', ['attachmentId' => (int)$attachment->getId()]);
	}

	public static function safeDisplayName(string $name): string
	{
		$name = basename($name);
		$name = preg_replace('/[^\p{L}\p{N}._\- ]+/u', '-', $name) ?? 'file';
		$name = trim($name, '.- ');
		if ($name === '') {
			$name = 'file';
		}
		return mb_substr($name, 0, 191);
	}

	private function assertExtensionAllowed(string $originalName, string $extension): void
	{
		$parts = explode('.', strtolower($originalName));
		if (count($parts) > 2) {
			foreach (array_slice($parts, 1, -1) as $inner) {
				if (in_array($inner, self::BLOCKED_INNER_EXTENSIONS, true)) {
					throw new ValidationException(['file' => 'double_extension_blocked']);
				}
			}
		}
		if (!in_array($extension, self::ALLOWED_EXTENSIONS, true)
			|| in_array($extension, self::BLOCKED_INNER_EXTENSIONS, true)) {
			throw new ValidationException(['file' => 'extension_not_allowed']);
		}
	}

	private function mimeAllowedFor(string $extension, string $mime): bool
	{
		$map = [
			'pdf' => ['application/pdf'],
			'png' => ['image/png'],
			'jpg' => ['image/jpeg'],
			'jpeg' => ['image/jpeg'],
			'gif' => ['image/gif'],
			'webp' => ['image/webp'],
			'txt' => ['text/plain'],
			'md' => ['text/plain', 'text/markdown'],
			'csv' => ['text/csv', 'text/plain'],
			'rtf' => ['application/rtf', 'text/rtf'],
			'zip' => ['application/zip'],
			'7z' => ['application/x-7z-compressed'],
			'doc' => ['application/msword'],
			'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
			'xls' => ['application/vnd.ms-excel'],
			'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
			'ppt' => ['application/vnd.ms-powerpoint'],
			'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
			'odt' => ['application/vnd.oasis.opendocument.text'],
			'ods' => ['application/vnd.oasis.opendocument.spreadsheet'],
			'odp' => ['application/vnd.oasis.opendocument.presentation'],
			'mp3' => ['audio/mpeg'],
			'mp4' => ['video/mp4'],
			'mov' => ['video/quicktime'],
			'log' => ['text/plain'],
			'json' => ['application/json', 'text/plain'],
			// svg/html allowed on upload (NN-11) but NEVER served inline:
			// download always sends Content-Disposition: attachment + nosniff.
			'svg' => ['image/svg+xml'],
			'html' => ['text/html', 'text/plain'],
			'htm' => ['text/html', 'text/plain'],
		];
		return in_array($mime, $map[$extension] ?? [], true);
	}

	/** @return array<string,mixed> */
	public function serialize(Attachment $attachment): array
	{
		return [
			'id' => (int)$attachment->getId(),
			'cardId' => (int)$attachment->getCardId(),
			'displayName' => (string)$attachment->getDisplayName(),
			'mime' => (string)$attachment->getMime(),
			'size' => (int)$attachment->getSize(),
			'uploadedBy' => (string)$attachment->getUploadedBy(),
			'createdAt' => $attachment->getCreatedAt(),
		];
	}

	private function now(): string
	{
		return $this->timeFactory->getDateTime()->format('Y-m-d H:i:s');
	}
}
