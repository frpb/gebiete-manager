<?php

namespace App\Module\Authentication\Form;

use App\Module\Authentication\Entity\Role;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

final class UserType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('email', EmailType::class, [
                'label' => 'E-Mail-Adresse',
                'constraints' => [
                    new NotBlank(message: 'Bitte eine E-Mail-Adresse eingeben.'),
                    new Email(message: 'Bitte eine gültige E-Mail-Adresse eingeben.'),
                    new Length(max: 180, maxMessage: 'Die E-Mail-Adresse darf höchstens {{ limit }} Zeichen lang sein.'),
                ],
            ])
            ->add('plainPassword', PasswordType::class, [
                'label' => 'Passwort',
                'mapped' => true,
                'required' => $options['password_required'],
                'help' => 'Mindestens 12 Zeichen.',
                'attr' => ['autocomplete' => 'new-password'],
                'constraints' => $options['password_required']
                    ? [
                        new NotBlank(message: 'Bitte ein Passwort eingeben.'),
                        new Length(min: 12, max: 4096, minMessage: 'Das Passwort muss mindestens {{ limit }} Zeichen lang sein.', maxMessage: 'Das Passwort darf höchstens {{ limit }} Zeichen lang sein.'),
                    ]
                    : [
                        new Length(min: 12, max: 4096, minMessage: 'Das Passwort muss mindestens {{ limit }} Zeichen lang sein.', maxMessage: 'Das Passwort darf höchstens {{ limit }} Zeichen lang sein.'),
                    ],
            ]);

        if ($options['allow_role_changes']) {
            $builder->add('roles', EntityType::class, [
                'class' => Role::class,
                'label' => 'Rollen',
                'multiple' => true,
                'expanded' => true,
                'choice_label' => static fn (Role $role): string => match ($role->getName()) {
                    'ROLE_ADMIN' => 'Administrator (ROLE_ADMIN)',
                    'ROLE_ZONE_EDIT' => 'Zonen und Stammdaten bearbeiten (ROLE_ZONE_EDIT)',
                    'ROLE_MAP_VIEWER' => 'Nur Karte mit Details (ROLE_MAP_VIEWER)',
                    default => $role->getName(),
                },
                'help' => '„Nur Karte“ beschränkt den Benutzer auf die Karte-DE – außer er hat zusätzlich eine der anderen Rollen.',
                'required' => false,
                'query_builder' => static fn (EntityRepository $repository) => $repository->createQueryBuilder('r')
                    ->where('r.name != :userRole')
                    ->setParameter('userRole', 'ROLE_USER')
                    ->orderBy('r.name', 'ASC'),
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'data_class' => UserFormData::class,
                'password_required' => true,
                'allow_role_changes' => true,
            ])
            ->setAllowedTypes('password_required', 'bool')
            ->setAllowedTypes('allow_role_changes', 'bool');
    }
}
