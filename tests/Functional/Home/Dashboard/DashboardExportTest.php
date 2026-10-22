<?php

namespace App\Tests\Functional\Home\Dashboard;

use App\Entity\Colonne;
use App\Entity\Utilisateur;
use App\Tests\Functional\ProjetTestFixturesTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Exports du dashboard : CSV (une ligne par tâche du projet, BOM UTF-8) et
 * PDF (dompdf, rapport du projet), gardes membre/admin, archivé en 404.
 */
final class DashboardExportTest extends WebTestCase
{
    use ProjetTestFixturesTrait;

    private const PASSWORD = 'test-export';

    protected function setUp(): void
    {
        $this->setUpProjetFixtures('Export');
    }

    protected function tearDown(): void
    {
        $this->tearDownProjetFixtures();
    }

    /**
     * CSV : en-tête français, une ligne par tâche du projet (pas d'autre
     * projet), accents et séparateurs protégés, BOM UTF-8.
     */
    public function testCsvExportContainsOneRowPerTaskOfTheProject(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Export CSV '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $fin = $this->createColonne($projet, 'Terminés', 2, null, null, Colonne::TYPE_FIN);
        $sprint = $this->createSprint($projet, 'Sprint Export '.$this->runId, new \DateTimeImmutable('-5 days'), new \DateTimeImmutable('+5 days'));
        $id = $projet->getId();

        $tache = $this->createTache($aFaire, 'Tâche ; accent é '.$this->runId, $this->chef, $this->chef);
        $tache->setDateEcheance(new \DateTimeImmutable('2026-10-20T14:30'));
        $tacheTerminee = $this->createTache($fin, 'Tâche fin '.$this->runId, $this->chef, null);
        $tacheTerminee->setSprint($sprint);
        $this->entityManager()->flush();

        // Un autre projet du chef, sa tâche ne doit pas sortir du CSV.
        $autre = $this->createProjet('Projet Export Autre '.$this->runId, $this->chef);
        $autreColonne = $this->createColonne($autre, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $this->createTache($autreColonne, 'Tâche autre projet '.$this->runId, $this->chef, $this->chef);

        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/csv');
        $this->assertResponseIsSuccessful();
        $this->assertSame('text/csv; charset=UTF-8', $this->client->getResponse()->headers->get('Content-Type'));
        $ceJour = (new \DateTimeImmutable())->format('Y-m-d');
        $this->assertSame('attachment; filename="taches-projet-export-csv-'.$this->runId.'-'.$id.'-'.$ceJour.'.csv"', $this->client->getResponse()->headers->get('Content-Disposition'));

        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringStartsWith("\u{FEFF}", $contenu, 'Le CSV doit démarrer par le BOM UTF-8.');
        $attendu = implode("\n", [
            'id;titre;création;priorité;responsable;échéance;terminaison;colonne;sprint;statut',
            $tache->getId().';"Tâche ; accent é '.$this->runId.'";'.$tache->getDateCreation()->format('Y-m-d H:i').';moyenne;Chef Export'.$this->runId.';2026-10-20 14:30;;A faire;;À faire',
            $tacheTerminee->getId().';Tâche fin '.$this->runId.';'.$tacheTerminee->getDateCreation()->format('Y-m-d H:i').';moyenne;;;;Terminés;Sprint Export '.$this->runId.';Terminée',
        ]);
        $this->assertSame($attendu, substr($contenu, 3));
        $this->assertStringNotContainsString('Tâche autre projet '.$this->runId, $contenu);
    }

    /**
     * Injection de formule CSV: un titre commençant par = est préfixé d'un
     * tab, Excel/LibreOffice ne l'évaluent plus à l'ouverture.
     */
    public function testCsvExportNeutralisesFormulaInjectionInTitles(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Export Injection '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $id = $projet->getId();

        $this->createTache($aFaire, '=HYPERLINK("http://exemple", "lien")', $this->chef, $this->chef);
        $this->entityManager()->flush();

        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/csv');
        $this->assertResponseIsSuccessful();

        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString("\t=HYPERLINK(", $contenu, 'Le titre doit être neutralisé par un tab.');
        $this->assertStringNotContainsString('";=', substr($contenu, 3), 'Aucun champ ne doit commencer par =.');
    }

    /**
     * PDF : réponse application/pdf (dompdf), nom de fichier du rapport du
     * projet, le rapport porte le nom du projet.
     */
    public function testPdfExportRendersTheProjectReport(): void
    {
        $this->chef = $this->refind($this->chef);
        $membre = $this->createUser('Membre', 'Export'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $projet = $this->createProjet('Projet Export PDF '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createMembreProjet($membre, $projet, 'membre');
        $fin = $this->createColonne($projet, 'Terminés', 1, null, null, Colonne::TYPE_FIN);
        $retarde = $this->createColonne($projet, 'A faire', 2, null, null, Colonne::TYPE_A_FAIRE);
        $id = $projet->getId();

        $tacheTerminee = $this->createTache($fin, 'Tâche pdf '.$this->runId, $this->chef, $membre);
        $tacheRetardee = $this->createTache($retarde, 'Tâche en retard '.$this->runId, $this->chef, $membre);
        $tacheRetardee->setDateEcheance(new \DateTimeImmutable('-3 days'));
        $this->entityManager()->flush();

        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/pdf');
        $this->assertResponseIsSuccessful();
        $this->assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        $ceJour = (new \DateTimeImmutable())->format('Y-m-d');
        $this->assertSame('attachment; filename="rapport-projet-export-pdf-'.$this->runId.'-'.$id.'-'.$ceJour.'.pdf"', $this->client->getResponse()->headers->get('Content-Disposition'));

        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringStartsWith('%PDF-', $contenu, 'Le PDF doit porter son en-tête.');
        $this->assertGreaterThan(2000, strlen($contenu));
        // Corps du rapport (streams Flate décompressés): nom du projet,
        // répartition par membre et retard réel.
        $texte = $this->texteRapport($contenu);
        $this->assertStringContainsString('Projet Export PDF '.$this->runId, $texte);
        $this->assertStringContainsString('Membre Export'.$this->runId, $texte);
        $this->assertStringContainsString('Retard cumulé : 72h', $texte);
        // Burndown et donut embarqués comme images XObject (PNG, dompdf ne
        // rend pas le SVG), légende de la répartition dans le corps.
        $this->assertSame(2, substr_count($contenu, '/Subtype /Image'), 'Le rapport doit embarquer le burndown et le donut.');
        $this->assertStringContainsString('Répartition des tâches par statut', $texte);
        $this->assertStringContainsString('À faire : 1 (33.3%)', $texte);
        $this->assertStringContainsString('En retard : 1 (33.3%)', $texte);
    }

    /**
     * Projet sans tâche : le rapport reste généré (200) mais sans graphique
     * (pas d'image XObject), l'état vide du dashboard s'applique.
     */
    public function testPdfExportWithoutTasksHasNoBurndownImage(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Export PDF SansTache '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $id = $projet->getId();

        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/pdf');
        $this->assertResponseIsSuccessful();

        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringStartsWith('%PDF-', $contenu);
        $this->assertSame(0, substr_count($contenu, '/Subtype /Image'), 'Sans tâche, le rapport ne doit pas embarquer de graphique.');
    }

    /**
     * Toutes les tâches hors des colonnes de statut (colonne libre, fenêtre
     * burndown valide) : le rapport embarque le burndown seul (1 image
     * XObject) et le message de la répartition vide.
     */
    public function testPdfExportWithoutStatusColumnsKeepsOnlyTheBurndownImage(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Export PDF Libre '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $libre = $this->createColonne($projet, 'Bac', 1);
        $this->createTache($libre, 'Tâche pdf libre '.$this->runId, $this->chef, $this->chef);
        $this->entityManager()->flush();
        $id = $projet->getId();

        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/pdf');
        $this->assertResponseIsSuccessful();

        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringStartsWith('%PDF-', $contenu);
        $texte = $this->texteRapport($contenu);
        $this->assertStringContainsString('Aucune tâche dans les colonnes de statut.', $texte);
        $this->assertSame(1, substr_count($contenu, '/Subtype /Image'), 'Le rapport doit embarquer le burndown seul, pas de donut.');
    }

    /**
     * Début du projet dans le futur (fenêtre burndown vide, tâche en colonne
     * de statut) : le rapport embarque le donut seul (1 image XObject) et
     * le message du burndown vide.
     */
    public function testPdfExportOfAFutureProjectKeepsOnlyTheDonutImage(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Export PDF Futur '.$this->runId, $this->chef);
        $projet->setDateDebut(new \DateTimeImmutable('+5 days'));
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $aFaire = $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $this->createTache($aFaire, 'Tâche pdf futur '.$this->runId, $this->chef, $this->chef);
        $this->entityManager()->flush();
        $id = $projet->getId();

        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/pdf');
        $this->assertResponseIsSuccessful();

        $contenu = (string) $this->client->getResponse()->getContent();
        $this->assertStringStartsWith('%PDF-', $contenu);
        $texte = $this->texteRapport($contenu);
        $message = 'Le projet démarre le '.(new \DateTimeImmutable('+5 days'))->format('d/m/Y').' : le diagramme de burndown est vide pour l\'instant.';
        $this->assertStringContainsString($message, $texte);
        $this->assertSame(1, substr_count($contenu, '/Subtype /Image'), 'Le rapport doit embarquer le donut seul, pas de burndown.');
    }

    /**
     * Un membre simple du projet peut ouvrir les deux exports, un non-membre
     * non-admin est refusé (403) sur les deux.
     */
    public function testExportsAreOpenToMembersAndRefusedToOutsiders(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Export Garde '.$this->runId, $this->chef);
        $this->entityManager()->flush();
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $membre = $this->createUser('Membre', 'Export'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->createMembreProjet($membre, $projet, 'membre');
        $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $this->createTache($this->refindColonne($projet), 'Tâche garde '.$this->runId, $this->chef, $this->chef);
        $id = $projet->getId();

        // Membre simple : les deux exports s'ouvrent.
        $this->logout();
        $this->login($membre->getEmail(), self::PASSWORD);
        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/csv');
        $this->assertResponseIsSuccessful();
        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/pdf');
        $this->assertResponseIsSuccessful();

        // Non-membre non-admin : refusé (403) sur les deux.
        $bob = $this->createUser('Bob', 'Export'.$this->runId, [Utilisateur::ROLE_MEMBRE]);
        $this->logout();
        $this->login($bob->getEmail(), self::PASSWORD);
        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/csv');
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/pdf');
        $this->assertResponseStatusCodeSame(403);

        // Admin : les deux exports s'ouvrent sans être membre.
        $admin = $this->createUser('Admin', 'Export'.$this->runId, [Utilisateur::ROLE_ADMIN]);
        $this->logout();
        $this->login($admin->getEmail(), self::PASSWORD);
        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/csv');
        $this->assertResponseIsSuccessful();
        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/pdf');
        $this->assertResponseIsSuccessful();
    }

    /**
     * Projet archivé : les deux exports sont inaccessibles (404), CSV comme
     * PDF, pour le chef lui-même.
     */
    public function testExportsAreGoneWhenTheProjectIsArchived(): void
    {
        $this->chef = $this->refind($this->chef);
        $projet = $this->createProjet('Projet Export Archive '.$this->runId, $this->chef);
        $this->createMembreProjet($this->chef, $projet, 'chef_projet');
        $this->createColonne($projet, 'A faire', 1, null, null, Colonne::TYPE_A_FAIRE);
        $this->createTache($this->refindColonne($projet), 'Tâche archive '.$this->runId, $this->chef, $this->chef);
        $id = $projet->getId();

        // Vérification avant archivage : les exports fonctionnent.
        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/csv');
        $this->assertResponseIsSuccessful();

        $this->refind($projet)->setArchive(true);
        $this->entityManager()->flush();

        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/csv');
        $this->assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/home/dashboard/projet-'.$id.'/export/pdf');
        $this->assertResponseStatusCodeSame(404);
    }

    // Helpers

    /**
     * Texte lisible du rapport PDF: les streams du corps sont compressés
     * (Flate), on décompresse et on recolle les chaînes des opérateurs
     * Tj/TJ dans l'ordre (le TJ scinde les mots par kerning).
     */
    private function texteRapport(string $pdf): string
    {
        preg_match_all('/stream\r?\n(.*?)endstream/s', $pdf, $chunks);
        $texte = '';

        foreach ($chunks[1] as $chunk) {
            $decompresse = @zlib_decode($chunk);
            $contenu = false === $decompresse ? $chunk : $decompresse;
            preg_match_all('/\(((?:[^()\\\\]|\\\\.)*)\)/s', $contenu, $litt);
            foreach ($litt[1] as $morceau) {
                $texte .= strtr($morceau, ['\\(' => '(', '\\)' => ')', '\\\\' => '\\']);
            }
        }

        // Les codes du corps sont 2 octets (paires 00 XX): on retire les
        // octets de poids fort, le reste est du WinAnsi 1 octet a convertir.
        return mb_convert_encoding(str_replace("\0", '', $texte), 'UTF-8', 'CP1252');
    }

    /**
     * Première colonne du projet (rechargée, le client a pu vidanger le
     * gestionnaire depuis sa création).
     */
    private function refindColonne(object $projet): \App\Entity\Colonne
    {
        $colonnes = $this->entityManager()
            ->createQuery('SELECT c FROM App\Entity\Colonne c WHERE c.projet = :projet')
            ->setParameter('projet', $projet)
            ->setMaxResults(1)
            ->getResult();
        $this->assertCount(1, $colonnes, 'Le projet doit avoir exactement une colonne dans ce test.');

        return $colonnes[0];
    }
}
