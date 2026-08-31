<?php

namespace Grocy\Services;

use Gumlet\ImageResize;

class FilesService extends BaseService
{
	const FILE_SERVE_TYPE_PICTURE = 'picture';

	// File groups that only ever hold images (used for upload-time processing and validation)
	const IMAGE_FILE_GROUPS = ['productpictures', 'recipepictures', 'userpictures'];

	// Allowed image file extensions for the image file groups above
	const ALLOWED_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

	public static function IsImageFileGroup($group)
	{
		return in_array($group, self::IMAGE_FILE_GROUPS);
	}

	public function __construct()
	{
		parent::__construct();

		$this->StoragePath = GROCY_DATAPATH . '/storage';
		if (!file_exists($this->StoragePath))
		{
			mkdir($this->StoragePath);
		}

		if (GROCY_MODE === 'demo' || GROCY_MODE === 'prerelease')
		{
			$dbSuffix = GROCY_DEFAULT_LOCALE;
			if (defined('GROCY_DEMO_DB_SUFFIX'))
			{
				$dbSuffix = GROCY_DEMO_DB_SUFFIX;
			}

			$this->StoragePath = $this->StoragePath . '/' . $dbSuffix;
			if (!file_exists($this->StoragePath))
			{
				mkdir($this->StoragePath);
			}
		}
	}

	private $StoragePath;

	public function DownscaleImage($group, $fileName, $bestFitHeight = null, $bestFitWidth = null)
	{
		$filePath = $this->GetFilePath($group, $fileName);
		$fileNameWithoutExtension = pathinfo($filePath, PATHINFO_FILENAME);
		$fileExtension = pathinfo($filePath, PATHINFO_EXTENSION);

		$fileNameDownscaled = $fileNameWithoutExtension . '__downscaledto' . ($bestFitHeight ? $bestFitHeight : 'auto') . 'x' . ($bestFitWidth ? $bestFitWidth : 'auto') . '.' . $fileExtension;
		$filePathDownscaled = $this->GetFilePath($group, $fileNameDownscaled);

		try
		{
			if (!file_exists($filePathDownscaled))
			{
				$image = new ImageResize($filePath);

				if ($bestFitHeight !== null && $bestFitHeight !== null)
				{
					$image->resizeToBestFit($bestFitWidth, $bestFitHeight);
				}
				elseif ($bestFitHeight !== null)
				{
					$image->resizeToHeight($bestFitHeight);
				}
				elseif ($bestFitWidth !== null)
				{
					$image->resizeToWidth($bestFitWidth);
				}

				$image->save($filePathDownscaled);
			}
		}
		catch (ImageResizeException $ex)
		{
			return $filePath;
		}

		return $filePathDownscaled;
	}

	public function DeleteFile($group, $fileName)
	{
		$filePath = $this->GetFilePath($group, $fileName);

		if (file_exists($filePath))
		{
			// Then the file is an image
			if (getimagesize($filePath) !== false)
			{
				// Also delete all corresponding "__downscaledto" files when deleting an image
				$this->DeleteDownscaledImages($group, $fileName);
			}

			unlink($filePath);
		}
	}

	// Deletes all cached "__downscaledto" variants for the given file (leaves the original untouched)
	public function DeleteDownscaledImages($group, $fileName)
	{
		$fileNameWithoutExtension = pathinfo($fileName, PATHINFO_FILENAME);
		$groupFolderPath = $this->StoragePath . '/' . $group;

		if (!file_exists($groupFolderPath))
		{
			return;
		}

		$files = scandir($groupFolderPath);
		foreach ($files as $file)
		{
			if (string_starts_with($file, $fileNameWithoutExtension . '__downscaledto'))
			{
				unlink($this->GetFilePath($group, $file));
			}
		}
	}

	// Resizes/re-compresses an uploaded image in place to keep stored originals reasonably sized.
	// Non-image files are left untouched (raw-passthrough preserved for non-picture file groups).
	// Throws when the raw file exceeds the configured maximum size (caught by the controller as a 4xx).
	public function ProcessUploadedImage(string $filePath)
	{
		if (!file_exists($filePath))
		{
			return;
		}

		$imageSize = getimagesize($filePath);

		// Not an image => leave untouched
		if ($imageSize === false)
		{
			return;
		}

		// Bound memory use for huge/corrupt files: reject before ever decoding into GD
		$maxFileSizeBytes = GROCY_FILES_IMAGE_UPLOAD_MAX_FILESIZE_MB * 1024 * 1024;
		if (filesize($filePath) > $maxFileSizeBytes)
		{
			unlink($filePath);
			throw new \Exception('The uploaded image exceeds the maximum allowed file size of ' . GROCY_FILES_IMAGE_UPLOAD_MAX_FILESIZE_MB . ' MB');
		}

		$maxDimension = GROCY_FILES_IMAGE_UPLOAD_MAX_DIMENSION;
		$sourceWidth = $imageSize[0];
		$sourceHeight = $imageSize[1];

		// Best-fit never upscales, so small images would pass through unchanged anyway -
		// skip re-encoding entirely to avoid a pointless re-compression of already-small images
		if ($sourceWidth <= $maxDimension && $sourceHeight <= $maxDimension)
		{
			return;
		}

		try
		{
			$image = new ImageResize($filePath);
			$image->quality_jpg = GROCY_FILES_IMAGE_UPLOAD_JPEG_QUALITY;
			$image->quality_png = GROCY_FILES_IMAGE_UPLOAD_PNG_COMPRESSION;
			$image->resizeToBestFit($maxDimension, $maxDimension);
			$image->save($filePath);
		}
		catch (\Gumlet\ImageResizeException $ex)
		{
			// Fail open: leave the raw file as uploaded (matches the previous zero-validation behavior)
		}
	}

	public function GetFilePath($group, $fileName)
	{
		$groupFolderPath = $this->StoragePath . '/' . $group;

		if (!file_exists($groupFolderPath))
		{
			mkdir($groupFolderPath);
		}

		return $groupFolderPath . '/' . $fileName;
	}
}
