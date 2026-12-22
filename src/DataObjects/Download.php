<?php

namespace Download;

use SilverStripe\ORM\FieldType\DBHTMLText;
use Exception;
use Download\DownloadCategory;
use SilverStripe\AssetAdmin\Forms\UploadField;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\CheckboxSetField;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;

class Download extends DataObject
{
    public static $convert_path = '/usr/bin/convert';

    /**
     * Beim dev/build den Dateischutz bestehender Downloads nachziehen
     */
    private static bool $sync_protection_on_build = true;

    protected static bool $protection_synced = false;

    protected static int $protected_writes = 0;

    private static string $table_name = 'Downloads';

    private static array $db = [
        'Title' => 'Text',
        'TagSortTitle' => 'Text',
        'SortOrder' => 'Int',
        'ShowNewDownload' => 'Boolean',
    ];

    private static array $has_one = [
        'File' => File::class,
        'PreviewThumbnail' => Image::class,
        'DownloadModule' => DownloadModule::class,
    ];

    private static array $many_many = [
        'DownloadCategories' => DownloadCategory::class,
    ];

    public function PreparedTitle(): string
    {
        return html_entity_decode(str_replace("|", "&shy;", $this->Title));
    }

    public function PublishFiles($CanViewType): void
    {
        $this->PublishFile($this->File(), $CanViewType);
        $this->PublishFile($this->PreviewThumbnail(), $CanViewType);
        $this->extend("UpdatePublishFiles", $CanViewType);
    }
    
    public function PublishFile($file, $CanViewType): void
    {
        if (!$file || !$file->exists()) {
            return;
        }

        $writefile = false;
        if ($file->CanViewType != $CanViewType) {
            $file->CanViewType = $CanViewType;
            $writefile = true;
        }
        
        if ($file->ViewerGroups()->count() > 0) {
            $writefile = true;
            foreach ($file->ViewerGroups() as $deleteGroup) {
                $file->ViewerGroups()->remove($deleteGroup);
            }
        }
        
        if ($writefile) {
            $file->PublishFile();
            $file->write();
        }
    }

    public function ProtectFiles($CanViewType, $ViewerGroups, $ViewerMembers = null): void
    {
        $this->ProtectFile($this->File(), $CanViewType, $ViewerGroups, $ViewerMembers);
        $this->ProtectFile($this->PreviewThumbnail(), $CanViewType, $ViewerGroups, $ViewerMembers);
        $this->extend("UpdateProtectFiles", $CanViewType, $ViewerGroups);
    }
    
    public function ProtectFile($file, $CanViewType, $ViewerGroups = null, $ViewerMembers = null): void
    {
        if (!$file || !$file->exists()) {
            return;
        }

        if ($CanViewType == "OnlyTheseMembers" && !$file->hasMethod('ViewerMembers')) {
            // Datei kennt keine Einzelpersonen: sicherheitshalber nur für Administratoren
            $CanViewType = "OnlyTheseUsers";
            $ViewerGroups = null;
        }

        $writefile = false;
        if ($file->CanViewType != $CanViewType) {
            $file->CanViewType = $CanViewType;
            $writefile = true;
        }
        
        if ($ViewerGroups != null && count($ViewerGroups) > 0 && $CanViewType == "OnlyTheseUsers") {
            $groupids = [];
            foreach ($ViewerGroups as $group) {
                $groupids[] = $group->ID;
                if ($file->ViewerGroups()->filter("ID", $group->ID)->Count() == 0) {
                    $file->ViewerGroups()->add($group);
                    $writefile = true;
                }
            }
            
            if ($groupids !== []) {
                foreach ($file->ViewerGroups()->exclude("ID", $groupids) as $removedGroup) {
                    $file->ViewerGroups()->remove($removedGroup);
                    $writefile = true;
                }
            }
        } else {
            foreach ($file->ViewerGroups() as $group) {
                $file->ViewerGroups()->remove($group);
                $writefile = true;
            }
        }

        if ($file->hasMethod('ViewerMembers')) {
            $memberids = [];
            if ($CanViewType == "OnlyTheseMembers" && $ViewerMembers != null) {
                foreach ($ViewerMembers as $member) {
                    $memberids[] = $member->ID;
                    if ($file->ViewerMembers()->filter("ID", $member->ID)->Count() == 0) {
                        $file->ViewerMembers()->add($member);
                        $writefile = true;
                    }
                }
            }

            $removedMembers = $memberids !== [] ? $file->ViewerMembers()->exclude("ID", $memberids) : $file->ViewerMembers();
            foreach ($removedMembers as $removedMember) {
                $file->ViewerMembers()->remove($removedMember);
                $writefile = true;
            }
        }

        if ($writefile) {
            $file->write();
            self::$protected_writes++;
        }
    }

    /**
     * CMS Fields
     * @return FieldList
     */
    public function getCMSFields()
    {
        $fields = parent::getCMSFields();

        $fields->removeByName([
            'DownloadCategories',
            'TagSortTitle',
            'DownloadModuleID',
            'SortOrder',
            'PreviewThumbnail',
        ]);
        $fields->addFieldToTab(
            'Root.Main',
            TextField::create(
                'Title',
                'Titel'
            )
        );
        $fields->addFieldToTab(
            'Root.Main',
            UploadField::create(
                'File',
                'Datei'
            )
        );
        if(Config::inst()->get("DownloadModuleConfig")["PreviewImageEnabled"]){
            $fields->addFieldToTab(
                'Root.Main',
                UploadField::create(
                    'PreviewThumbnail',
                    'Vorschau Bild'
                )
            );
        }
        
        if (Config::inst()->get("DownloadModuleConfig")["CategoriesEnabled"]) {
            $fields->addFieldToTab('Root.Main', CheckboxSetField::create('DownloadCategories', 'Kategorien', DownloadCategory::get()->map()));
        }
        
        $fields->addFieldToTab('Root.Main', CheckboxField::create('ShowNewDownload', 'Als NEU markieren'));

        $this->extend('updateCMSFields', $fields);
        return $fields;
    }

    public function RenderMe($Layout = Download::class): DBHTMLText
    {
        return $this->renderWith($Layout);
    }

    /**
     * Event handler called after writing to the database.
     */
    protected function onAfterWrite()
    {
        parent::onAfterWrite();
        if ($this->PreviewThumbnailID == 0 && Config::inst()->get("DownloadModuleConfig")["PreviewImageEnabled"]) {
            //\SilverStripe\Dev\Debug::dump($this->File()->FileName);die;
            $store = Injector::inst()->get(AssetStore::class);
            $file_filename = Director::baseFolder() . "/public/assets" . str_replace("assets/", "", $store->getAsURL($this->File()->FileName, $this->File()->getHash()));
            if (!file_exists($file_filename)) {
                $file_filename = Director::baseFolder() . "/public/assets/.protected" . str_replace("assets/", "", $store->getAsURL($this->File()->FileName, $this->File()->getHash()));
            }
            
            $tmpdir = null;
            $absoluteFilePath = null;
            try {
                // nur echte PDF-Endung, nicht ".pdf" irgendwo im Pfad
                if (strtolower(pathinfo((string) $this->File()->FileName, PATHINFO_EXTENSION)) === "pdf" && file_exists($file_filename)) {
                    $cache_filename = basename(str_replace(".pdf", "", str_replace("Uploads/", "", $this->File()->Name)) . ".jpg");
                    // eigenes, nicht vorhersagbares Temp-Verzeichnis statt fester Datei in /tmp
                    $tmpdir = rtrim(sys_get_temp_dir(), "/") . "/dl_" . bin2hex(random_bytes(8));
                    if (!@mkdir($tmpdir, 0700)) {
                        throw new Exception("Temp-Verzeichnis konnte nicht angelegt werden");
                    }

                    $absoluteFilePath = $tmpdir . "/" . $cache_filename;
                    $command = self::$convert_path . ' ' . escapeshellarg('pdf:' . $file_filename . '[' . (0) . ']') . ' -background "#FFFFFF" -flatten -quality 90 ' . escapeshellarg($absoluteFilePath);
                    $out = shell_exec($command);
                    if (file_exists($absoluteFilePath)) {
                        $img = Image::create();
                        $img->setFromLocalFile($absoluteFilePath, 'Uploads/' . $cache_filename);
                        $img->write();

                        // Das Bild veröffentlichen
                        if ($img->hasMethod('publishSingle')) {
                            $img->publishSingle();
                        } else {
                            $img->doPublish();
                        }

                        $this->PreviewThumbnailID = $img->ID;
                        $this->write();
                    }
                }
            } catch (Exception $ex) {

            } finally {
                // Vorschaubild nicht in /tmp liegen lassen
                if ($absoluteFilePath !== null && file_exists($absoluteFilePath)) {
                    @unlink($absoluteFilePath);
                }

                if ($tmpdir !== null && is_dir($tmpdir)) {
                    @rmdir($tmpdir);
                }
            }

        }
        
        if (($this->Title == null || $this->Title == "") && $this->TagSortTitle != "") {
            $this->Title = $this->TagSortTitle;
            $this->write();
        }
        
        if ($this->TagSortTitle != $this->Title) {
            $this->TagSortTitle = $this->Title;
            $this->write();
        }
        
        $this->SyncFileProtection();
    }

    /**
     * Zieht beim dev/build den Dateischutz aller Downloads geschützter Seiten
     * nach (Bestandsdaten). Es wird nur geschützt, nie freigegeben; Dateien,
     * die auch an einer öffentlichen Download-Seite hängen, bleiben unberührt.
     * Abschaltbar über Download\Download.sync_protection_on_build: false
     */
    public function requireDefaultRecords()
    {
        parent::requireDefaultRecords();
        if (self::$protection_synced || !static::config()->get('sync_protection_on_build')) {
            return;
        }

        self::$protection_synced = true;
        $errors = 0;
        Versioned::withVersionedMode(function () use (&$errors) {
            Versioned::set_stage(Versioned::DRAFT);
            foreach (static::get()->filter("DownloadModuleID:GreaterThan", 0) as $download) {
                try {
                    $page = $download->DownloadModule();
                    $restriction = $page && $page->exists() ? self::get_view_restriction($page) : null;
                    if ($restriction !== null && !$download->SharesFilesWithPublicPage()) {
                        $download->ProtectFiles($restriction['type'], $restriction['groups'], $restriction['members']);
                    }

                    $download->ProtectLiveFiles($restriction);
                } catch (\Throwable $throwable) {
                    $errors++;
                }
            }
        });

        if (self::$protected_writes > 0 || $errors > 0) {
            DB::alteration_message(
                'Downloads: Dateischutz an ' . self::$protected_writes . ' Datei-Datensaetzen nachgezogen'
                . ($errors > 0 ? ', ' . $errors . ' Downloads mit Fehler uebersprungen' : ''),
                $errors > 0 ? 'error' : 'changed'
            );
        }
    }

    /**
     * Ermittelt den tatsächlich wirksamen Seitenschutz einer Seite. Bei
     * CanViewType "Inherit" entscheidet die Elternkette, zuletzt die SiteConfig.
     *
     * @param \SilverStripe\CMS\Model\SiteTree $page
     * @return array|null null = öffentlich, sonst ['type' => ..., 'groups' => ..., 'members' => ...]
     */
    public static function get_view_restriction($page): ?array
    {
        if (!$page || !$page->exists()) {
            return null;
        }

        $record = $page;
        for ($i = 0; $i < 100 && $record->CanViewType === 'Inherit'; $i++) {
            $parent = $record->ParentID ? $record->Parent() : null;
            if (!$parent || !$parent->exists()) {
                $record = $page->getSiteConfig();
                break;
            }

            $record = $parent;
        }

        if (!$record) {
            return null;
        }

        switch ($record->CanViewType) {
            case 'LoggedInUsers':
                return ['type' => 'LoggedInUsers', 'groups' => null, 'members' => null];
            case 'OnlyTheseUsers':
                // ohne Gruppe = nur Administratoren, also ebenfalls geschützt
                return ['type' => 'OnlyTheseUsers', 'groups' => $record->ViewerGroups(), 'members' => null];
            case 'OnlyTheseMembers':
                return [
                    'type' => 'OnlyTheseMembers',
                    'groups' => null,
                    'members' => $record->hasMethod('ViewerMembers') ? $record->ViewerMembers() : null,
                ];
        }

        return null;
    }

    /**
     * Gleicht den Schutz von Datei und Vorschaubild mit dem Schutz der Seite ab.
     * Downloads ohne Seite werden nicht angefasst.
     */
    public function SyncFileProtection(): void
    {
        $page = $this->DownloadModule();
        if (!$page || !$page->exists()) {
            return;
        }

        $restriction = self::get_view_restriction($page);
        if ($restriction !== null) {
            $this->ProtectFiles($restriction['type'], $restriction['groups'], $restriction['members']);
        } else {
            $this->PublishFiles($page->CanViewType);
        }

        $this->ProtectLiveFiles($restriction);
    }

    /**
     * Zieht den Schutz am veröffentlichten Stand der Dateien nach. Ohne diesen
     * Schritt bleibt eine bereits veröffentlichte Datei im öffentlichen
     * Asset-Store, solange die Seite nicht erneut veröffentlicht wird.
     * Maßgeblich ist der veröffentlichte Stand der Seite; ist die Seite noch
     * nicht veröffentlicht, gilt der übergebene Schutz des Entwurfs.
     * Es wird hier nur geschützt, nie freigegeben.
     *
     * @param array|null $fallbackRestriction
     */
    public function ProtectLiveFiles($fallbackRestriction = null): void
    {
        if (!$this->isInDB()) {
            return;
        }

        $id = $this->ID;
        Versioned::withVersionedMode(function () use ($id, $fallbackRestriction) {
            Versioned::set_stage(Versioned::LIVE);
            $live = static::get()->byID($id);
            if (!$live || !$live->DownloadModuleID) {
                return;
            }

            $page = $live->DownloadModule();
            $restriction = $page && $page->exists() ? self::get_view_restriction($page) : $fallbackRestriction;
            if ($restriction === null || $live->SharesFilesWithPublicPage()) {
                return;
            }

            $live->ProtectFiles($restriction['type'], $restriction['groups'], $restriction['members']);
        });
    }

    /**
     * Hängt Datei oder Vorschaubild zusätzlich an einem Download einer
     * öffentlichen Seite (im aktuellen Stand)?
     */
    public function SharesFilesWithPublicPage(): bool
    {
        $fileids = array_values(array_filter([(int) $this->FileID, (int) $this->PreviewThumbnailID]));
        if ($fileids === []) {
            return false;
        }

        $others = static::get()
            ->exclude("ID", $this->ID)
            ->filterAny(["FileID" => $fileids, "PreviewThumbnailID" => $fileids]);
        foreach ($others as $other) {
            $page = $other->DownloadModule();
            if ($page && $page->exists() && self::get_view_restriction($page) === null) {
                return true;
            }
        }

        return false;
    }
    
}
