<?php
namespace App\Controller;

use Symfony\Component\Routing\Annotation\Route;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

class OSController extends AbstractController
{
    #[Route('/os', name: 'os')]
    public function osAction(): JsonResponse
    {
        $projectDir = $this->getParameter('kernel.project_dir');
        $imagesDir = $projectDir . '/images';
        $isoDir = $projectDir . '/iso';

        $response = [
            'IP' => [],
            'lxc' => [],
            'qemu' => [],
            'iso' => [],
            'files' => [
                'images' => [],
                'iso' => [],
            ]
        ];

        // "-1" : one container name per line, no header lines (lxc-ls without
        // -1 would leak the "Name"/"State" header into the inventory).
        $lxcProcess = shell_exec("sudo lxc-ls -1 2>/dev/null");
        if (is_string($lxcProcess)) {
            $response['lxc'] = array_values(array_filter(array_map('trim', explode("\n", $lxcProcess))));
        }

        $cmd="ip addr show dev ".$this->getParameter('app.network.lab.interface');
        $ip=shell_exec($cmd);
        if (is_string($ip) && preg_match('/inet ([0-9.]+)\/[0-9]+/', $ip, $matches)) {
            $response['IP'] = $matches[1];
        } else    $response['IP'] = "";

        // Reference files: regular files only, no directories, no hidden files
        // and no in-progress copy (.part/.tmp) — a file is only published under
        // its final name after the copy has been verified (atomic rename).
        $response['qemu'] = $this->listReferenceFiles($imagesDir);
        $response['iso'] = $this->listReferenceFiles($isoDir);

        // No hash here (too expensive on multi-GB files): size and mtime are
        // enough for the inventory, hashes are checked during a copy.
        $response['files']['images'] = $this->describeFiles($imagesDir);
        $response['files']['iso'] = $this->describeFiles($isoDir);

        return new JsonResponse($response);
    }

    /**
     * List the reference files of a directory (empty array when it is missing).
     */
    private function listReferenceFiles(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            // Hidden files
            if ($entry[0] === '.') {
                continue;
            }
            // In-progress copies and temporary files
            if (str_ends_with($entry, '.part') || str_ends_with($entry, '.tmp')) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (!is_file($path)) {
                continue;
            }
            $files[] = $entry;
        }
        sort($files);
        return $files;
    }

    /**
     * Size/mtime of each reference file of a directory, keyed by file name.
     */
    private function describeFiles(string $dir): array
    {
        $info = [];
        foreach ($this->listReferenceFiles($dir) as $name) {
            $path = $dir . '/' . $name;
            $info[$name] = [
                'size' => filesize($path),
                'mtime' => (int) filemtime($path),
            ];
        }
        return $info;
    }

   }
