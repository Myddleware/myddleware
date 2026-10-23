<?php

namespace App\Entity;

use App\Repository\WorkflowAuditRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: WorkflowAuditRepository::class)]
class WorkflowAudit
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private $id;

    #[ORM\ManyToOne(targetEntity: Workflow::class)]
    #[ORM\JoinColumn(nullable: false)]
    private $workflow;

    #[ORM\Column(type: 'datetime')]
    private $dateCreated;

    #[ORM\Column(name: 'data', type: 'json', nullable: false)]
    private $data;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getWorkflow(): ?Workflow
    {
        return $this->workflow;
    }

    public function setWorkflow(?Workflow $workflow): self
    {
        $this->workflow = $workflow;

        return $this;
    }

    public function getDateCreated(): ?\DateTimeInterface
    {
        return $this->dateCreated;
    }

    public function setDateCreated(\DateTimeInterface $dateCreated): self
    {
        $this->dateCreated = $dateCreated;

        return $this;
    }

    public function getData(): ?array
    {
        // Data stored as a JSON string by the old versions of Myddleware
        if (is_string($this->data)) {
            return json_decode($this->data, true) ?? [];
        }

        return $this->data;
    }

    public function setData(array $data): self
    {
        $this->data = $data;

        return $this;
    }
}
