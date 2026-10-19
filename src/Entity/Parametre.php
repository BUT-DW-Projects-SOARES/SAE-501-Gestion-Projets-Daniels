<?php

namespace App\Entity;

use App\Repository\ParametreRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Réglage de l'application (table "parametre", clé/valeur). Valeur effective :
 * en base si présente, sinon défaut, écriture en base, jamais dans les .env.
 */
#[ORM\Entity(repositoryClass: ParametreRepository::class)]
#[ORM\Table(name: 'parametre')]
// Nom d'index repris de la migration commitée : sans lui, le diff
// proposerait le renommage vers un nom haché de Doctrine.
#[ORM\UniqueConstraint(name: 'uniq_parametre_cle', columns: ['cle'])]
class Parametre
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    private string $cle;

    #[ORM\Column(length: 512)]
    private string $valeur;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCle(): string
    {
        return $this->cle;
    }

    public function setCle(string $cle): static
    {
        $this->cle = $cle;

        return $this;
    }

    public function getValeur(): string
    {
        return $this->valeur;
    }

    public function setValeur(string $valeur): static
    {
        $this->valeur = $valeur;

        return $this;
    }
}
