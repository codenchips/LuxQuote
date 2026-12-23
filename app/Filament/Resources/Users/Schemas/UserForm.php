<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Enums\BusinessUnit;
use App\Models\PermissionGroup;
use App\Models\User;
use App\Services\AdminGroupGuard;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('User Details')
                    ->description('Basic account information and role assignment.')
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('email')
                            ->label('Email address')
                            ->email()
                            ->unique(ignoreRecord: true)
                            ->required()
                            ->maxLength(255),
                        CheckboxList::make('business_units')
                            ->label('Business Units')
                            ->options(BusinessUnit::options())
                            ->columns(3)
                            ->required()
                            ->minItems(1)
                            ->rules(['array'])
                            ->nestedRecursiveRules([Rule::in(array_keys(BusinessUnit::options()))]),
                        Select::make('permission_group_id')
                            ->label('Group')
                            ->relationship(
                                'permissionGroup',
                                'name',
                                modifyQueryUsing: fn (Builder $query): Builder => app(AdminGroupGuard::class)->isAdminGroupMember(auth()->user())
                                    ? $query
                                    : $query->where('slug', '!=', AdminGroupGuard::GroupSlug),
                            )
                            ->preload()
                            ->searchable()
                            ->disabled(fn (?User $record): bool => ($record?->permissionGroup?->isAdminGroup() ?? false)
                                && ! app(AdminGroupGuard::class)->isAdminGroupMember(auth()->user()))
                            ->required()
                            ->default(fn (): ?int => PermissionGroup::where('slug', 'user')->value('id')),
                    ]),
                Section::make('Password')
                    ->description('Leave blank when editing to keep the current password.')
                    ->schema([
                        TextInput::make('password')
                            ->password()
                            ->autocomplete('new-password')
                            ->formatStateUsing(fn (): null => null)
                            ->confirmed()
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->required(fn (string $context): bool => $context === 'create')
                            ->maxLength(255),
                        TextInput::make('password_confirmation')
                            ->label('Confirm password')
                            ->password()
                            ->autocomplete('new-password')
                            ->formatStateUsing(fn (): null => null)
                            ->dehydrated(false)
                            ->required(fn (string $context): bool => $context === 'create'),
                    ]),
            ]);
    }
}
