<?php
namespace App\Controller;

use App\Model\Antrag;
use App\Model\FormData;
use App\Repository\AntragRepository;
use App\Service\EmailService;
use Hengeb\Router\Attribute\PublicAccess;
use Hengeb\Router\Attribute\Route;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Response;

class EditController extends Controller
{
    public function __construct(
        private AntragRepository $repository,
        private EmailService $emailService,
    ) {}

    #[Route('GET /edit/{id=>antrag}/?token={token}'), PublicAccess]
    public function form(Antrag $antrag, string $token): Response
    {
        if (!$antrag->validateEditToken($token)) {
            return $this->render('EditController/tokenInvalid');
        }

        if (!$antrag->getDaten()->isEditable()) {
            return $this->showOutdatedVersionError();
        }

        return $this->render('EditController/form', [
            'antrag' => $antrag,
            ...$antrag->getDaten()->toArray(),
            'formVersion' => $antrag->getDaten()->getVersion(),
        ]);
    }

    #[Route('POST /edit/{id=>antrag}/?token={token}'), PublicAccess]
    public function submit(Antrag $antrag, string $token, ParameterBag $submittedData): Response
    {
        if (!$antrag->validateEditToken($token)) {
            return $this->render('EditController/tokenInvalid');
        }

        $daten = $antrag->getDaten();
        if (!$daten->isEditable()) {
            return $this->showOutdatedVersionError();
        }

        $dataIsValid = $daten->updateFromForm($submittedData);

        $birthday = FormData::parseBirthdayInput($submittedData->get('mhn_geburtstag'));
        if ($birthday) {
            $daten->set('mhn_geburtstag', $birthday);
        } else {
            $this->setTemplateVariable('invalidBirthday', true);
            $dataIsValid = false;
        }

        if (!$dataIsValid) {
            return $this->form($antrag, $token);
        }

        $antrag->setStatus(Antrag::STATUS_NEU_BEWERTEN, 0);
        $this->repository->save($antrag);

        $this->emailService->sendToTeam('Antrag bearbeitet', "Ein Antrag wurde von der*dem Antragstellenden bearbeitet:\n" . $antrag->getUrl());

        return $this->render('EditController/success');
    }

    private function showOutdatedVersionError(): Response
    {
        return $this->showError('Die Daten in dieser Version des Formulars können nicht mehr geändert werden. Bitte wende dich an die Aufnahmekommission.', 403);
    }
}
