<?php

namespace App\Filament\Admin\Resources\RosterUpdates;

use App\Filament\Admin\Resources\RosterUpdates\Pages\ListRosterUpdates;
use App\Filament\Admin\Resources\RosterUpdates\Pages\ViewRosterUpdate;
use App\Models\RosterUpdate;
use App\Models\Training\WaitingList;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class RosterUpdateResource extends Resource
{
    protected static ?string $model = RosterUpdate::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-list-bullet';

    protected static string|\UnitEnum|null $navigationGroup = 'User Management';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Details')->columnSpanFull()->schema([
                    DatePicker::make('created_at')->label('Ran'),
                    DatePicker::make('period_start'),
                    DatePicker::make('period_end'),
                ]),
                Section::make('Statistics')
                    ->statePath('data')
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('roster_size_before_removal')->label('On the roster before removal'),
                        TextInput::make('roster_size_after_removal')->label('On the roster after removal'),
                        TextInput::make('removed_from_roster')->label('Removed from roster'),
                        TextInput::make('home_members_removed')->label('Home members removed from roster'),
                        TextInput::make('visiting_and_transferring_removed')->label('V/T removed from roster'),
                        TextInput::make('removed_from_waiting_lists')->label('Removed from waiting lists')
                            ->formatStateUsing(fn ($state) => collect($state)->map(function ($value, $key) {
                                $waitingList = WaitingList::withTrashed()->where('id', '=', $key)?->first();

                                return "$waitingList?->name: $value";
                            })->implode('; ')),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Ran')->dateTime(),
                TextColumn::make('period_start')->date(),
                TextColumn::make('period_end')->date(),
            ])
            ->recordActions([
                ViewAction::make(),
            ])->defaultSort('created_at', 'DESC');
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRosterUpdates::route('/'),
            'view' => ViewRosterUpdate::route('/{record}'),
        ];
    }
}
