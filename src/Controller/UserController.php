<?php

namespace App\Controller;

use App\Entity\User;
use App\Enum\BookingStatus;
use App\Form\ChangePasswordFormType;
use App\Form\UserFormType;
use App\Repository\BookingRepository;
use App\Repository\UserRepository;
use App\Repository\ZoneRepository;
use App\Security\EmailVerifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Address;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UserController extends AbstractController
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly BookingRepository $bookingRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly EmailVerifier $emailVerifier,
        private readonly TranslatorInterface $translator,
        private readonly ZoneRepository $zoneRepository
    ) {
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/user', name: 'app_home_user')]
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $statusValue = (string) $request->query->get('status', '');
        $status = '' === $statusValue ? null : BookingStatus::tryFrom($statusValue);
        $scope = (string) $request->query->get('scope', 'upcoming');
        $scope = \in_array($scope, ['upcoming', 'past', 'all'], true) ? $scope : 'upcoming';
        $page = max(1, $request->query->getInt('page', 1));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tokyo'));
        $ZoneId = $request->query->getInt('zone', 0);
        $zone = $this->zoneRepository->findAll();
        $pagination = $this->bookingRepository->paginateForUser(
            $user,
            $page,
            5,
            $status,
            $scope,
            $now,
            $ZoneId
        );

        return $this->render('user/index.html.twig', [
            'user' => $user,
            'bookings' => $pagination['items'],
            'pagination' => $pagination,
            'summary' => $this->bookingRepository->getUserDashboardSummary($user, $now),
            'zones' => $zone,
            'filters' => [
                'status' => $status?->value ?? '',
                'scope' => $scope,
                'zone' => $ZoneId,
            ],
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/profil', name: 'app_user_profile')]
    public function profile(): Response
    {
        $user = $this->getUser();

        return $this->render('user/informations.html.twig', [
            'user' => $user,
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/profil/modifier', name: 'app_user_profile_edit')]
    public function editProfile(
        #[Autowire(env: 'MAILER_ADDRESS')]
        string $mailerAddress,
        Request $request,
    ): Response {
        /** @var User $user */
        $user = $this->getUser();

        $originalEmail = $user->getEmail();

        $form = $this->createForm(UserFormType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $emailChanged = $originalEmail !== $user->getEmail();

            if ($emailChanged) {
                $existingUser = $this->userRepository->findOneBy(['email' => $user->getEmail()]);
                if ($existingUser && $existingUser->getId() !== $user->getId()) {
                    $form->get('email')->addError(
                        new FormError(
                            $this->translator->trans('flash.error_email', domain: 'validators'),
                        )
                    );

                    return $this->render('user/edit_informations.html.twig', [
                        'form' => $form->createView(),
                    ]);
                }

                $user->setIsVerified(false);
            }

            $this->entityManager->flush();

            if ($emailChanged) {
                $locale = $user->getLanguage();
                $this->emailVerifier->sendEmailConfirmation(
                    'app_verify_email',
                    $user,
                    new TemplatedEmail()
                        ->from(new Address($mailerAddress, 'Setoushi Circus Factory'))
                        ->to($user->getEmail())
                        ->locale($locale)
                        ->subject($this->translator->trans('subject.email_update', domain: 'emails', locale: $locale))
                        ->htmlTemplate('user/mails/email_update.html.twig')
                        ->context(['emailLocale' => $locale]),
                    ['context' => 'profile_update']
                );

                $this->addFlash('warning', $this->translator->trans('flash.email_changed_warning'));
            } else {
                $this->addFlash('success', $this->translator->trans('flash.update_success'));
            }

            return $this->redirectToRoute('app_user_profile');
        }

        return $this->render('user/edit_informations.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/profil/mot-de-passe', name: 'app_user_change_password')]
    public function changePassword(Request $request, UserPasswordHasherInterface $passwordHasher): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $form = $this->createForm(ChangePasswordFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $newPassword = $form->get('plainPassword')->getData();

            $user->setPassword($passwordHasher->hashPassword($user, $newPassword));

            $this->entityManager->flush();

            $this->addFlash('success', $this->translator->trans('account.password.update_success', domain: 'profile'));

            return $this->redirectToRoute('app_user_profile');
        }

        return $this->render('user/change_password.html.twig', [
            'form' => $form->createView(),
        ]);
    }
}
